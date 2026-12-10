# Event catalog

The source of truth for what each ledger records. The standard behind it (who / what / when /
why, append-only, same transaction) is CLAUDE.md, "Accountability standard"; the design was
approved as build step 5 on 2026-10-03. `EventsCatalogTest` keeps this file and the code
identical: a type, reason rule or ledger added in one must be added in the other.

## How an event is recorded

```php
$connection->transactional(function () use (...) {
    // 1. lock the subject (FOR UPDATE), 2. check, 3. change it, then:
    $this->fetchTable('FoodOrderEvents')->record($this->eventContext(), FoodOrderEventsTable::SERVED, $order, [
        'changes' => ['status' => ['open', 'served']],
        'columns' => ['amount' => $order->total],
    ]);
});
```

- **Lock, then check, then change, then record** (an official rule): re-read the subject with
  `FOR UPDATE` inside the transaction, check against that row, change it, record the event. It
  applies to every ledgered action, named first for invoice settlement, reservation check-in/out
  and correction, and expense and purchase order approvals. Test it: the second of two identical
  requests is refused and records nothing (`LedgerWritesApiTest` does this for serve and cancel).
- **One way in:** `EventLedgerBehavior::record()`. It refuses to run outside a transaction, so if
  the event can't be written the change rolls back with it.
- **Context:** `AppController::eventContext()` (built once per request) or
  `EventContext::system()` for jobs. It carries the actor, their role at that moment, the
  property, the correlation id, the source and the reason.
- **Append-only:** ledger tables refuse updates and deletes, including `updateAll()`/`deleteAll()`.
  A mistake is corrected by a new event with `corrects_event_id`.
- **Feed:** each event also writes one `activity_index` row in the same transaction.

## Shared columns (every ledger)

`property_id`, the subject id, `event_type`, `actor_id` (NULL only for `system`/`import`),
`actor_role`, `source` (`web` | `system` | `import`), `reason`, `changes` (JSON, before/after),
`snapshot` (JSON, the facts as they were), `correlation_id`, `occurred_at` (UTC), `corrects_event_id`,
`created`, plus typed columns for anything filtered or summed.

## Correlation ids (mandatory)

`CorrelationIdMiddleware` gives every request one id, returned as the `X-Request-Id` header on
every response (errors included) and never taken from the client. Every event of the request
carries it, so `ActivityIndexTable::forCorrelation($propertyId, $id)` reconstructs a whole
business action across ledgers: a checkout, a settlement, a correction, a cancellation after
payment. Jobs get `system-<job>-<uuid>`; rows backfilled from before step 5 get
`import-<table>-<id>`.

The same id prefixes every server log line written during the request (`[req:<id>]`,
`App\Log\RequestIdFormatter`), and deployed environments log to stderr, which Railway keeps. So
one id links a user's report (the id shown with an error), the server log and the event records.

## The activity feed (decided 2026-10-03)

**Long term, Operations → Activity is an event feed:** one line per business event (placed,
served, cancelled, settled, checked in, corrected…), each with who did it, rather than one line
per record showing its current state. In step 5 the feed stays visually identical to today
(`ActivityFeedApiTest` pins it: an order shows its current status). It moves to event lines when
the invoice and reservation ledgers arrive (steps 6 and 8), with a test for each new line type.

**Step 6: the first event lines.** Invoice events appear as their own lines (`type: 'invoice'`):
`settled` (with SI/OR numbers), `settled_on_creation` (downpayment collected), `line_reversed`
(with the line and reason), `line_reversed_on_cancel` and `refund_recorded`. `opened` and
`line_added` stay out: every sale and stay posts them and the sale lines already show. These lines
show the event as it happened, at `occurred_at` with its actor and amount; imported history has
`actor: null` and `recorded: false` and the screen says "Not recorded". Stock and sale lines are
unchanged (`FeedEquivalenceApiTest`). At the same instant: stock, then sales, then invoice events.
Grouping one action's events under its correlation id is for the step 8 feed redesign
(`docs/BACKLOG.md`).

## Reasons

A type in `REQUIRES_REASON` can't be recorded without one; the endpoint also checks first with
`authorizeElevated()`, so the user gets a clear 400 before anything changes. `REASON_GRACE`
lists required types still accepted without a reason during a compatibility window (a released
frontend can't send one yet). Grace entries are removed in the release that closes the window.

Every use of a grace entry logs a warning (`reason grace used: <table> <type> recorded without a
reason (subject <id>)`). A window closes only after the frontend that sends a reason has run in
production for at least one release **and** these lines have stopped appearing in Railway's logs.
The UI asks with the shared `ReasonModal` (`frontend/src/components/ReasonModal.jsx`): first for
cancelling a served, paid POS sale; next for invoice reversals and reservation delete, correct and
backdate.

## Backfills

Every backfill of history into a ledger or `activity_index` is **idempotent** (re-running adds
nothing), **auditable** (`source = 'import'`, `import-<table>-<id>` correlation ids, a per-property
count check logged) and **repeatable** (a batched command beside the migration). It never invents
what the data didn't record: no actor, no reason, no unobserved event.

The first one is `App\Event\ActivityBackfill` (step 5, part 3): a `placed` event for every sale
without one, and an `activity_index` row for every POS event and stock movement without one. It runs
once in the `BackfillActivityIndex` migration and again any time with `bin/cake activity_backfill`
(`--property N`, `--check-only`). It never changes a ledger row (old `stock_movements` keep their
nulls; only their index row says `import-`), and leaves out rows with no recorded time, counting
them as undated in the check.

## Privacy

Snapshots keep the minimum: ids, amounts, states, room numbers and a guest's id and display name.
Never contact details, government ID numbers or other sensitive personal data. Redaction (for an
erasure request) will be one controlled routine that blanks personal fields in snapshots and
records its own `redacted` event; it's the only sanctioned change to a ledger row.

## Ledgers

### food_order_events (`FoodOrderEvents`)

POS sales. Subject `food_order_id`; activity subject `food_order`. Typed columns: `amount`, `method` and
`idempotency_key` (refunds).

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `placed` | | | A sale is placed (`FoodOrdersTable::place()`) |
| `served` | | | An open sale is served |
| `cancelled` | | | A sale is cancelled, other than below |
| `cancelled_after_payment` | yes | | A served and paid sale is cancelled (`pos.sale.cancel_paid`) |
| `refunded` | yes | | Money is returned for a paid sale ("Was money returned?" yes on cancelling it, or `POST /food-orders/{id}/refund` later): `amount` negative, `method`; once per sale |

The grace for `cancelled_after_payment` ended in G8 (production had recorded none without a
reason). No ledger has a grace entry left.

Recorded by `FoodOrdersTable::place()`, `serve()` and `cancelOrder()`, each in one transaction
with the order row locked (`FOR UPDATE`) before its check, so a double click can't serve or
restock twice. A sale's stock movements share its correlation id.

### stock_movements (`StockMovements`)

Inventory. The row *is* the movement, so `StockMovementsTable::record()` builds it and
`EventLedgerBehavior::write()` stamps the shared columns: `receptionist_id` is the actor column,
`direction` implies the type (not stored again; `activity_index` has it), and the row's own
`reason` ("restock", "food_order", what a Manager typed) is kept. Subject `inventory_item_id`;
activity subject `inventory_item`. Snapshot: item name, unit, quantity after.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `moved_in` | | | Stock comes in (restock, return, opening balance, a sale's restock on cancel) |
| `moved_out` | | | Stock goes out (consumed, issued, retired, sold) |

`record()` locks the item row (`FOR UPDATE`) and computes the new quantity from it, so two
movements of one item can't both start from the same quantity. Creating an item and its opening
stock are one transaction.

**Intentional exception for history (decided 2026-10-03):** rows from before step 5 have no
`correlation_id`, `actor_role`, `source` or `occurred_at`, and **keep them NULL for good**. Filling
them in would mean rewriting ledger rows or inventing facts, both against the accountability model.
NULL there means "predates step 5". Every new row must have them: `EventLedgerBehavior` stamps them
on each write, so the columns stay nullable in the schema while new writes can't leave them empty.

### invoice_events (`InvoiceEvents`)

Finance: invoices (build step 6). Subject `invoice_id`; activity subject `invoice`. Typed columns:
`amount`, `method` and `idempotency_key` (refunds), `total_after`, `invoice_line_id`, `invoice_number`, `or_number`, `difference` and `approval_basis` (Void & Reissue). Snapshot: guest id and
display name, reservation, status, total. Recorded only by `InvoicesTable`, each change locked
(`FOR UPDATE`), checked, made and recorded in one transaction.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `opened` | | | A guest's invoice is opened (`openInvoiceFor()`, the guest row locked so there's one) |
| `line_added` | | | A charge, discount, credit or extra is posted (`addLine()`; refused on a settled invoice) |
| `line_reversed` | yes | | A Manager reverses a line by hand (`finance.invoice.reverse`, `POST /invoices/{id}/lines/{lineId}/reverse`, or Front Desk's `POST /reservations/{id}/reverse-room-charge`) |
| `line_reversed_on_cancel` | | | A line's source was cancelled (a sale, a reservation's charges) |
| `settled` | | | An invoice is settled, once; carries the SI/OR numbers. A replacement's also carries `difference` (its corrected gross less the original's), `intended_difference` and `difference_differs_from_intended` when they disagree, and `credit_overhang` when it returned money; `same_user_approved_and_settled` (kind, category, text) when the person who approved the void settled it (Void & Reissue) |
| `settled_on_creation` | | | An invoice created settled (an advance booking's downpayment) |
| `refund_recorded` | | | Before step 7c: a downpayment refund written as a line on the settled invoice. No longer written; its rows and lines stay as history |
| `refunded` | yes | | A Manager returns money against a settled invoice (`finance.invoice.refund`, `POST /invoices/{id}/refund`): `amount` negative, `method`; the invoice is untouched |
| `refunded_on_cancel` | | | The downpayment refund when an advance booking is cancelled (policy in `changes`): `amount` negative, `method`; once per invoice |
| `void_requested` | yes | | A settled room-charge invoice is asked to be voided (`POST /invoices/{id}/void-request`): `changes` carry the request, `intended_total` and `intended_difference`; typed `difference` |
| `void_approved` | yes | | An approver accepts the request (`POST /invoice-voids/{id}/approve`); typed `approval_basis` (`HIGHER`, `PEER`, `PEER_AFTER_WAIT`, `SELF_APPROVED_NO_HIGHER_APPROVER`) and `difference` |
| `void_rejected` | yes | | An approver turns the request down; `approval_basis` as above |
| `void_withdrawn` | yes | | The requester takes the request back |
| `voided` | yes | | On the original invoice, in the same transaction as `void_approved`: it is voided and replaced (`changes.replaced_by`, cancelled SI/OR); the invoice, its lines and its numbers are not edited |
| `reissued_from` | | | On the replacement: where it came from, lines copied, deposits re-applied and the cash credit (`changes`) |

Rules (decided 2026-10-03):
- **Lines are never deleted.** A reversed line stays, answered by a negative line with
  `reverses_line_id`; the total is the sum of all lines (floored at zero after a reversal, as
  removing lines always was). "Is this charge posted?" checks use `InvoiceLinesTable::find('active')`,
  which ignores both; the reservation delete guard still counts them, as history.
- **Settled invoices are immutable.** Money given back is a refund event (`refunded`,
  `refunded_on_cancel`; step 7c), never a line, so the invoice still matches its printed SI/OR.
  The step 6 exception (`refund_recorded`, a refund line on the downpayment invoice) is no longer
  written; Collections counts those old lines as cash out on the day they were written.
- **A refund is recorded exactly once** (step 7c): the screen sends an `idempotency_key` made
  when the refund dialog opens (unique index; a repeat is 409 and records nothing), a sale has at
  most one `refunded`, an invoice at most one `refunded_on_cancel`, and an invoice is never
  refunded beyond what it collected less earlier refunds. `occurred_at` is the refund's date: no
  backdating.
- **Settlement is idempotent:** a second settle is refused, consumes no receipt number, records no
  event and changes no figure (`SettlementApiTest`).

### reservation_events (`ReservationEvents`)

Front Desk: the reservation lifecycle (build step 8, approved 2026-10-04 as R1–R8). Subject
`reservation_id`; activity subject `reservation`. Typed columns: `room_id`, `status_after`.
Snapshot: guest id and display name, room number, dates, status, guest count. `changes` holds
`{field: {before, after}}` for every tracked field that changed (including the Senior/PWD
beneficiaries with names and ID numbers, and the extra charges); a creation holds `{after: …}` and a
deletion `{before: …}`. Written only by `ReservationsController`, one event per action, with the
reservation row locked (`ReservationsTable::lockReservation()`), re-checked, changed and recorded in
one transaction.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `booked` | | | A future booking is created (it holds the room) |
| `walked_in` | | | A walk-in is created, checked in at once (it occupies the room) |
| `backdated` | yes | | A Manager enters a past stay, or moves a booking's check-in before today; `occurred_at` is when it was entered, the stay's dates are in `changes` |
| `edited` | | | A booking is changed before check-in |
| `corrected` | yes | | A Manager corrects a checked-in or checked-out stay |
| `discount_changed` | | | A booking's discounts change after it was made (setting or changing a referral amount needs a reason, asked by the controller) |
| `checked_in` | | | Check-in (`early_check_in` in `changes` when its fee was posted) |
| `checked_out` | | | Check-out (`room_charge_posted` when the check-out posted it) |
| `cancelled` | | | Cancelled with no money taken |
| `cancelled_after_payment` | yes | | Cancelled after a downpayment was collected or charges were posted |
| `marked_no_show` | | | The guest never arrived (from the check-in date; no undo). `changes` holds the status, `deposit_retained` (amount kept) and `charges_reversed`; a reason is asked by the controller when posted charges are reversed. Setting, changing or clearing a hold-until is part of `edited` (`hold_until`); a passed hold records nothing |
| `rebooked` | yes | | A booking holding a deposit is replaced (Rebook): one on the closed reservation (`changes`: status, `rebooked_to`, `deposit_moved`, `charges_reversed`), one on the new one (`after`, `rebooked_from`, `deposit_moved`); no separate `cancelled` or `booked` event |
| `deleted` | yes | | A Manager deletes a reservation entered by mistake: soft, the whole reservation in `changes` |
| `booking_reference_added` | | | A missing online Booking ID (blank or a placeholder such as "-") is filled in later, while the reservation can still be edited; `changes` holds before/after |

Rules (decided 2026-10-04):
- **One event per action**, refused with the action: the second of two identical check-ins,
  check-outs, cancellations, corrections, backdated entries or deletions is refused, records no
  event and changes nothing (`ReservationEventsApiTest`). An edit that changes nothing is refused.
- **A referral discount needs a reason** (R3) when it is set or changed, at booking or on an edit;
  statutory and channel discounts don't (law and configuration decide them).
- **Soft delete** (R4): `reservations.deleted_at`; `ReservationsTable` hides deleted rows from every
  query unless asked (`find('all', withDeleted: true)`). The row, its discounts and extras stay; no
  restore. Deleted means "historically happened", not "temporarily hidden".
- **Money stays in `invoice_events`**: a check-out's room charge, a cancellation's reversals and
  refund share the action's correlation id with its reservation event; nothing is copied.
- **`reservations.receptionist_id` is legacy** (R6): never the actor. Since G8b it is not written
  or returned; the values recorded before stay in the column and in imported snapshots (L-D2).
- **Timeline and feed** (part 2): `GET /reservations/{id}/history` merges these events with the
  invoice events of the reservation's money; Operations → Activity shows every type but `edited`.
  Staff actions today count distinct requests per actor across all ledgers (`activity_index`).
- **History before step 8** (`BackfillReservationEvents`, `bin/cake activity_backfill`): a creation
  event at `created` (`walked_in` for a walk-in, `booked` otherwise), `checked_in` at
  `checked_in_at` (not for walk-ins and past stays, created checked in), `checked_out` at
  `checked_out_at`, `cancelled` at `cancelled_at`. Actor, role, reason and room are NULL; the
  snapshot keeps `receptionist_id` as `last_touched_by_before_step_8`, the room and status as
  `room_at_import` / `status_at_import`; a stay whose moments predate its `created` is flagged
  `backdated_entry`. Edits, corrections, discount changes and deletions before step 8 were never
  recorded and aren't imported; a reservation with no `created` is left out and counted.

### config_changes (`ConfigChanges`)

Configuration (build step 9, approved 2026-10-04 as C1–C9 plus impact classes). One shared ledger
for every configuration table: room rates, promo rates, booking sources, extra charges, rooms,
receipt booklets, menu items (with their recipe and options), inventory categories, property
records. Subject `entity_id` with `entity_type` (`room_rate`, `promo_rate`, `booking_source`,
`extra_charge`, `room`, `receipt_series`, `menu_item`, `inventory_category`, `property`, `deposit_date_rule`, `reservation_rule`, `time_settings`, `pay_period`, `housekeeping_settings`, `stock_count_settings`, `supplier`, `purchasing_settings`, `overtime_setting`); the
activity-index row's subject type is the entity type. Typed columns: `entity_type`, `entity_id`,
`impact`. `changes`: `{after: …}` on creation, `{before: …}` on deletion, `{field: {before,
after}}` on an update (a menu item's `recipe`, `options` and `option_prices` included). Snapshot:
`{label}` (the row's name, room number, source…). Written only by `ConfigAuditBehavior`, inside the
save's own transaction.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `created` | | | A configuration row is added |
| `updated` | | | Audited fields change; **a reason is required when the impact is `price`** (enforced by `ConfigAuditBehavior`) |
| `deleted` | yes | | A row is soft-deleted (`deleted_at`): every value kept |
| `baseline_recorded` | | | Import: the row as it stood when the audit began (no actor) |

Impact classes (highest of the changed fields; a creation or deletion takes the entity's own):
`price` (feeds a price: room rate, promo multiplier and its source/room, extra-charge amount, menu
and option prices, subscription fee) > `booking` (what can be booked: rooms, booking sources, a
charge switched on or off) > `operational` (how the property runs: room number and type, rate
descriptions, menu names, recipes and availability, subscription status) > `administrative`
(names and records: receipt booklets, inventory categories, labels).

Rules (decided 2026-10-04):
- **No actor, no save:** a save that changes an audited field must carry `eventContext` (jobs and
  auto-seeding pass a system context: the built-in early check-in charge is recorded with
  `source: system`). Ignored fields are operational and need none: a room's `status` (the future
  Rooms module, C5) and a receipt booklet's `next_number` (usage).
- **Soft delete only** (C3): a hard delete is refused; deleted rows are hidden from top-level
  queries unless `withDeleted`, but still load through associations (a reservation keeps its
  deleted room's number). No restore.
- **No empty change:** an edit that changes nothing is refused ("Nothing to change") and records
  nothing.
- **History before step 9** (part 2, `ConfigBaseline`): one `baseline_recorded` per row with no
  change, its values at import, dated at import, no actor or reason, correlation
  `import-config-<entity>-<id>`; idempotent, checked per property. Nothing earlier is invented.
- **Read by** Settings → Change log (`GET /config-changes`, Manager; property records:
  `GET /platform/property-changes`, Platform Owner) and, for price changes to existing rows and deletions only,
  Operations → Activity (C4). A booking's price view (`GET /reservations/{id}/price`) lists the
  changes to its rate inputs since it was made.
- **Side effects are their own changes, in the same request:** a booking source created by a
  promo-rate save; each sub-category detached when its parent category is deleted.

### access_events (`AccessEvents`)

Access (build step 10, approved 2026-10-05; part 1 = release 10a). Every change to who can get
in, and every sign-in. Subject `subject_user_id`: the person whose access it is; the actor is
whoever acted (the Manager who reset a password, the person signing in). Typed columns: `scope`
(`property` | `platform`), `user_agent` and `client_address` (sign-ins only, as the edge
reported them: kept to recognise a sign-in, never used to allow or refuse, A4). **Platform
events** (the Platform Owner's own account and sign-ins) have no `property_id` (`scope =
platform`, A2) and are never indexed. A person's events are recorded at their membership's
property (Phase 3d-1: the active membership's, else the most recent one's, else none), never
`users.property_id`; `account_created`, written before the membership exists, names its property.
Events already recorded keep their property. **Only account administration is indexed** for the feed
(`FEED_TYPES`: created, deactivated, reactivated, password reset); sign-ins never are (A9).
Snapshot: `{name, role, role_name}` of the person from their membership (never their email). Written by `AuthController` and
`UsersController` (and `create_user`, as `system`), each under a `FOR UPDATE` lock on the user
row, in the change's own transaction.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `account_created` | | | An account is made (`changes.after`: name, role, property, active; never the email; since 3c-2 the role is `{id, code, name}`) |
| `account_renamed` | | | Its name changes |
| `account_deactivated` | yes | | It's switched off; its session ends in the same request (`session_ended`) |
| `account_reactivated` | yes | | It's switched back on; no old session comes back (F1) |
| `password_reset` | yes | | Someone sets another person's password; their session ends |
| `password_changed` | | | A person changes their own, giving their current one (A10) |
| `signed_in` | | | A successful sign-in (`changes.ended_other_session` when it replaced a session) |
| `sign_in_failed` | | | A wrong password for an existing account; **no actor** (nobody was proven) |
| `sign_in_locked` | | | The failure that paused the address (login throttle) |
| `sign_in_refused` | | | The right password, but no way in: an inactive account (answered as any failure), no active membership (`changes.because = no_membership`, step 10b), or a suspended subscription (`changes.because = subscription_suspended`, answered 403 with the reason, step 10b) |
| `signed_out` | | | The person signs out |
| `session_ended` | | | A deactivation or a password set ended the person's session (`changes.because`) |
| `membership_granted` | | | A person gets a role at a property: a new account (`UsersController`, `create_user`) (`membership_id`, `role_id`; `changes.after`: property, role; since 3c-2 the role is `{id, code, name}`, a custom role only from the Platform Owner) |
| `membership_imported` | | | Import (step 10b): a membership made from the account's `users.role` / `users.property_id`; **no actor** |
| `membership_role_changed` | yes | | The Platform Owner changes a person's role at a property (`changes.role` before/after, `membership_id`, `role_id` = the new role); their session ends (`session_ended`). Since 3c-2 the membership ends and a new one starts at the same moment (`changes.membership` before/after ids; `membership_id` = the new one), and each role is `{id, code, name}`; earlier events carry codes and changed the membership in place |
| `platform_access_granted` | | | The platform flag is set: `create_user` for an owner, or the import for today's Platform Owner (platform scope) |
| `support_access_started` | yes | | The Platform Owner opens a support session at one property (A6): read-only, 60 minutes (`support_session_id`; `changes.after`: property, expires_at). Recorded **at the hotel** (`property_id` = the session's), so its Manager sees it |
| `support_access_used` | | | One request made during a support session (`changes`: method, path), refused ones too; written before the request runs, or it doesn't run. Not in the feed |
| `support_access_ended` | | | The Platform Owner or the property's Manager ends a session early (`changes.ended_by`: `platform_owner` \| `manager`; reason optional). **Expiry records nothing**: the end time was fixed at the start |
| `data_exported` | | | A Manager downloads a CSV export (step 10c): `changes` = `{dataset, from, to, rows}`, never the rows; with the device, like a sign-in. In the feed (one Activity line, X4); no reason (X2) |

Rules (decided 2026-10-05):
- **A failed sign-in has no actor** and `source: web` (`EventContext::unauthenticated()`): the
  one exception to "a web event has an actor". A failure for an address with no account isn't
  stored (no subject, and the typed address could be a password, A3); the server log says one
  happened, with the request id.
- **Failed, locked and refused attempts are recorded best effort**: if the write fails, the
  person still gets their answer and the log says so. A successful sign-in and its event are one
  transaction.
- **Nothing to change is refused**: deactivating an inactive account (a repeated request)
  answers 400 and records nothing.
- **History before step 10** (`AccessBackfill`, migration `BackfillAccountHistory`, A13): one
  `account_created` per account, dated at its own `created`, no actor or reason, correlation
  `import-users-<id>`, its active state at import in the snapshot. Deactivations, resets and
  sign-ins before step 10 were never recorded and aren't invented. An account naming a property
  that doesn't exist, or with no creation time, is reported and left out.
- **Memberships (step 10b, Permissions Phase 2).** Access is read from the person's active
  membership (`property_memberships`: user × property × role, never deleted, ended with
  `ended_at`) and its role's `role_permissions`, or from the platform flag (`users.is_platform`).
  Typed columns `membership_id` and `role_id`. The role presets and their grants are seeded from
  `Permissions::ROLE_GRANTS` by migration with **no event**: they are code a migration ships, not
  something a person did (Phase 3 makes roles editable, and audited). A sign-in with the right
  password but no active membership is `sign_in_refused` with `changes.because = no_membership`.
- **Support access (step 10b, part 2, A6).** The session's state is `support_sessions` (open until
  `ended_at` or `expires_at`); its history is these events, all with `support_session_id`. Support
  events are about the Platform Owner (`subject_user_id`) but belong to the hotel: `record()` takes a
  `propertyId` option for ledgers with platform events. Started and ended join Operations → Activity.
- **Membership import** (`MembershipImport`, migration `ImportMemberships`): one
  `membership_imported` per Manager or Front Desk account with an existing property and no
  membership, dated at the import, no actor or reason, correlation `import-users-<id>`; the
  membership's `started_at` is the account's own `created`; inactive accounts keep their
  membership (nobody ended it) and say `active_at_import` in the snapshot. One
  `platform_access_granted` per owner account. Idempotent; re-run with `bin/cake activity_backfill`.
- **Read by** your own account (`GET /auth/sign-ins`, everyone), a Manager for their staff
  (`GET /users/{id}/access-history`, `staff.access_history.view`), and Operations → Activity
  (account administration only).

### guest_events (`GuestEvents`)

Guest records (final review G3, approved 2026-10-09 as GU1–GU5). Subject `guest_id`. Written by
`GuestsController` (add, edit) and by a booking (`ReservationsController::resolveGuestId()` /
`completeGuest()`), in the change's own transaction, under a `FOR UPDATE` lock on the guest row.
Snapshot: `{guest_id, name}` only. `changes` keeps before/after values, contact details included
(GU5): they fall under the retention routine when it's built (G5), which clears values, never events.
**Only renames, look-alike overrides and the three merge types are indexed** for the feed (`FEED_TYPES`, GU4, A7). Read by
Managers only (`GET /guests/{id}/history`, `guests.guest.view_history`, GU1).

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `registered` | | | A new guest: `changes.via` = `guests` (Guests → Add) \| `reservation` (a booking) \| `walk_in` (a walk-in booking), `changes.after` = the details |
| `registered_despite_matches` | yes | | A new guest although look-alike guests existed (same name and email or phone): `changes.matches` lists them; Guests → Add with `force`, or a booking with `new_guest_force` + `new_guest_reason` (GU3) |
| `details_updated` | | | Nationality, address, phone, email or guest type changed: field => before/after |
| `renamed` | yes | | The full name changed (GU2): past invoices show the guest's current name |
| `details_completed` | | | A booking filled empty fields on a returning guest (never overwrites): field => after |
| `imported` | | | Import: one per guest from before G3, at its own `created`, **no actor**; `snapshot.changed_since_registration` when `modified` is later |
| `merged_away` | yes | | A7: this guest was merged into another (`guests.guest.merge`): `changes.into` = `{id, name}`, `changes.kept` = field => `filled` \| `survivor` \| `retired` |
| `merge_received` | yes | | A7: another guest was merged into this one: `changes.from` = `{id, name}`, and field => before/after for each field the merge wrote (contact values included: retention clears them like `details_updated`) |
| `unmerged` | yes | | A7: a merge was undone (`guests.guest.unmerge`): `changes.from`, `restored` and `left_as_is` (field names only); what came back onto the survivor is its own `renamed` / `details_updated` |

Rules: an edit that changes nothing is refused (400) and records nothing; the booking form's
look-alike check also runs on the server (409 unless `new_guest_force`). History before G3
(`GuestHistoryImport`, migration `ImportGuestHistory`, `bin/cake activity_backfill`): idempotent,
correlation `import-guests-<id>`, edits before G3 never invented.

### room_events (`RoomEvents`)

Room service availability (final review G4, approved 2026-10-09 as R1–R5). Subject `room_id`. A
room's `service_status` (`in_service` | `maintenance` | `out_of_service`) has one writer,
`RoomsController::service()`, under a `FOR UPDATE` lock on the room row; occupancy is separate (only
check-in and check-out set it, and their events are in `reservation_events`). Typed columns
`service_before` and `service_after`. Snapshot: `{room_id, room_number}`. **Every type but the
import is indexed** for the feed (R2). Read by Managers only (`GET /rooms/{id}/history`,
`rooms.room.view_history`, R1), with the request id of each change.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `maintenance_started` | yes | | A room goes under maintenance (off sale briefly): the reason says what's wrong |
| `maintenance_completed` | | | Maintenance → in service (reason optional) |
| `taken_out_of_service` | yes | | A room goes out of service, from in service or maintenance (Managers, `rooms.room.remove_from_service`) |
| `returned_to_service` | | | Out of service → in service (Managers; reason optional) |
| `imported` | | | Import: a room under maintenance when history began; **no actor, no reason, no start time** (dated when the import saw it) |

Rules: a change to the status a room already has is refused (400) and records nothing. A check-in,
a walk-in and a past stay still going are refused into a room not in service; a booking for later
dates is refused only when the room is out of service (R3). Check-out never clears maintenance.
Occupancy can't be set by hand (R4). `rooms.status` is occupancy only (occupied | available) since
G8b: migration `NormalizeRoomOccupancy` turned the old combined `maintenance` copies into
`available` (the service state stays in `service_status` and its history here); a pre-G4 value with
no service state is left as it is and counted.
History before G4 (`RoomServiceImport`, migration `ImportRoomService`, `bin/cake activity_backfill`):
idempotent, correlation `import-rooms-<id>`.

### platform_setting_events (`PlatformSettingEvents`)

Platform-wide settings (final review G6, approved 2026-10-09 as E-D1–E-D6); today the
subscription-enforcement phase. Subject `platform_setting_id` (a `platform_settings` row). Platform
events: no property, never in a property's Activity. Typed columns `value_before` and
`value_after`; `changes` holds the phase and the phase in force before and after, and the ceiling.
A change's snapshot keeps the properties per enforced stage before and after, and how many moved to
a stricter stage (counts only). Written only by `App\Platform\Enforcement` under a `FOR UPDATE` lock
on the setting row. Read by the Platform Owner (`GET /platform/enforcement`, E-D4). Kept
indefinitely.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `enforcement_phase_recorded` | | | Once, at release: the phase already in force; **no actor, no reason** (who set it and why were never recorded), source `import` |
| `enforcement_phase_raised` | yes | | The Platform Owner moves the phase one step forward (`platform.enforcement.manage`) |
| `enforcement_phase_lowered` | yes | | The Platform Owner moves the phase back to any earlier one (the rollback) |
| `enforcement_ceiling_observed` | | | The app first sees a new `APP_SUBSCRIPTION_ENFORCEMENT` value (at start-up): **when it was observed, not when or by whom it was set**; source `system` |

Rules (E-D3): forward one phase at a time, back to any earlier one, a reason both ways; the same
phase is refused and records nothing. The ceiling only ever lowers the phase in force. Self-check:
`bin/cake enforcement` (one baseline; each change starts where the last ended; the setting equals
the last change; the ceiling seen is the ceiling now), logged at every start-up.

### role_events (`RoleEvents`)

Role definitions (final review G7, approved 2026-10-12 as R-D1–R-D6): the presets (`admin` Manager,
`receptionist` Front Desk Staff, and since the starter roles migration `property_owner`, `housekeeping`,
`maintenance`, `cashier`, `storekeeper`, `accountant`) and the permissions each holds, plus a history-only `platform` role
for the Platform Owner's code-defined grants (R-D5). Subject `role_id`; typed column `permission`.
Platform events: no property, never in Activity. Written only by `App\Auth\RoleDefinitions`, called
from migrations: **no actor** (a deploy, source `system`), the reason the migration gives (the
approval it implements), the migration as the request id (`migration-<Name>`; platform grants
observed at start-up: `release-<commit>`), and a snapshot with the release commit when the platform
reports it and how many active memberships held the role (R-D6). Read by Managers
(`GET /roles/history`) and the Platform Owner (`GET /platform/role-history`). Kept indefinitely.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `role_created` | yes | | A role preset is created |
| `role_renamed` | yes | | A role's display name changes (its code never does) |
| `permission_granted` | yes | | A permission is added to a role (`RoleDefinitions::grant()`, or the Platform Owner's code grants observed at start-up) |
| `permission_revoked` | yes | | A permission is removed: `RoleDefinitions::revoke()`, also from a migration's `down()` ("Rolled back: …") |
| `role_imported` | | | Import: a role as it stood when history began, dated by its row's `created`; **no actor, no reason** |
| `permission_imported` | | | Import: a grant that existed when history began, dated by its row's `created`; **no actor, no reason**; no earlier removal is known |
| `role_copied` | yes | | Phase 3b: a custom role created as a copy (the Platform Owner); `changes` keep the source and **its permissions at that moment** (the template); a copy never follows its source later |
| `role_description_changed` | yes | | Phase 3b: a custom role's description changed |
| `role_archived` | yes | | Phase 3b: a custom role archived; only with no active membership (PH-D6) |
| `role_restored` | yes | | Phase 3b: an archived custom role restored |
| `permission_declined` | yes | | Phase 3b: a permission granted to a built-in after a custom role was created, explicitly not added to it (PH-D5, E3b-D3) |

Rules (R-D2): grants the code defines are added by `grant()`; a grant is removed only by `revoke()`,
by name, with a reason. Any other difference between data and code, or between the data and its
history, is a **warning** from the read-only start-up check (`bin/cake roles --observe`), never a fix.

**Custom roles (Permissions Phase 3b, approved 2026-10-12 as E3b-D1–D5).** The Platform Owner
creates (`role_created`, or `role_copied` from any role), edits and archives custom roles in the app
(`/platform/roles`); built-ins (`kind = system`) stay code-defined and are refused (PH-D1). These
events have the **Platform Owner as actor**, source `web`, the reason, the request id, and a
snapshot of who held the role (`active_memberships`, `memberships_by_property`: active memberships of
active accounts). A save carries the role's version (its latest event id) and is refused with 409
if the role changed since (E3b-D2). A permission-set change is one `permission_granted` /
`permission_revoked` per difference under one request id, so history replays; the start-up check
verifies custom roles' history against their grants. Custom roles are given to people only from
Phase 3c.

### deposit_events (`DepositEvents`)

Deposits taken against reservations (Reservation Types phase 2, approved 2026-12-02). Subject
`deposit_id` (a `deposits` row: one per payment, never deleted; state `held`, `applied`, `retained`
, `refunded` or `voided`). A deposit is a payment record, not an invoice line: the guest's invoice keeps its
full total and an applied deposit comes off the balance due. Written only by `DepositsTable`, under
a `FOR UPDATE` lock on the deposit row (and the invoice, when applying); a repeat of any action is
refused and records nothing. Typed columns `amount` (signed: positive for money taken, applied,
retained or moved; negative for money given back), `reservation_id`, `invoice_id`, `method`,
`transaction_reference`. Snapshot: guest id and display name only, reservation id, state, amount,
method. **Money:** a deposit is Collected on the day of its `deposits.received_at` (the recording
time, or an earlier day a Manager entered with a reason, within the property's deposit date rules:
the `received` event keeps when it was recorded, and `changes.received_on` the day); a voided
deposit counts on no day; a deposit can't be applied for more than its invoice still owes;
`refunded_on_cancel` and `refunded` are Refunded on the day the money went back; `applied`,
`retained` and `transferred` move no money. A Manager refund carries a request key, taken once per
property. A `received` event's `changes` copy the policy in force (default rate for the type, the
retention rate). `received`, `refunded_on_cancel`, `retained` and `refunded` show in the Operations
feed. Cancelling a reservation releases an applied deposit from its open invoice and settles it
(90% back, 10% kept) in the same transaction.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `received` | | | A deposit is taken (amount, method, optional transaction reference, duplicate request key) |
| `applied` | | | A held deposit is put against the guest's open invoice when the room charge posts |
| `refunded_on_cancel` | | | The share of a held deposit given back when the reservation is cancelled |
| `retained` | | | The share kept after a cancellation, or the whole deposit after a no-show (`changes.policy.rule`) |
| `transferred` | | | A held or applied deposit moves to another reservation of the same guest (Rebook); an applied one is released from its invoice (`changes`) and held again |
| `reapplied` | | | An applied deposit moves from a voided invoice to its replacement (Void & Reissue); no money moves |
| `refunded` | yes | | A Manager gives back a retained deposit, or one recorded by mistake |
| `voided` | yes | | A Manager cancels a wrong entry still held, within the date rules; no money moves |

A `received` event for an earlier day, and a `voided` event, carry `changes.exported_before`
(`[{exported_at, exported_by, from, to}]`) when a collections export covering that day had already
been made (G7); the key is absent otherwise.

### time_entry_events (`TimeEntryEvents`)

Time keeping (Time keeping T1; contract `specs/timekeeping-t1-contract.md`). Subject
`time_entry_id`; `staff_id` (a real column) is the person the entry is about. Written by
`TimeController` (the clock) and `TimeCorrectionsController` (a Manager's changes) in the same
transaction as the change, **lock order: the person's `users` row first, then the entry, then the
timesheet**; one open entry per person across all properties. Every clocking time comes from the
server (a body that carries one is refused, 422, nothing recorded). Snapshot: `{time_entry_id,
staff_id, business_date, user_name}`; `changes` holds before/after times and the `break_id`.
**Clock events stay out of the Activity feed** (the Time screens show them); a Manager's three types
below are indexed for it and shown there as `time_entry` lines (who, whose entry, when, reason). A Manager never
changes their own entry (K1).

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `clocked_in` | | | A person starts an entry at the server's time, on the hotel day of that moment |
| `break_started` | | | A break begins (`changes.break_id`, `changes.paid` = the policy then) |
| `break_ended` | | | A break ends; also when a clock-out in a read-only subscription (`changes.closed_by_clock_out`) or a Manager's close (`changes.closed_by_correction`) ends an open break |
| `clocked_out` | | | The open entry closes at the server's time |
| `entry_corrected` | yes | | A Manager changed times or breaks (`changes`: before/after; `breaks`: added, changed, voided with ids); closing an open entry is `changes.clocked_out_at: [null, …]` (K5) |
| `entry_added_by_manager` | yes | | A Manager added a missed entry for someone (origin `manager`) |
| `entry_voided` | yes | | A Manager voided an entry: it stays, kept out of totals |

Rules: a repeated action is refused (400) and records nothing. An open entry can be closed by its
person for 24 hours; after that only a Manager can. A submitted or approved period refuses every
change until it is reopened; nothing is recorded in the future, no entry runs over 24 hours, entries
of one person never overlap. A correction that moves an entry to another hotel day is refused when
the old or the new period is frozen.

### timesheet_events (`TimesheetEvents`)

Timesheets (Time keeping T1, slice 3). Subject `timesheet_id`; `staff_id` (the person) and
`period_start` are real columns. A person-period has a row from its first submit; the row is never
deleted. Written by `TimesheetsController` under a lock on the person's `users` row, then the
timesheet. Snapshot: `{timesheet_id, staff_id, period_start, period_end, worked_minutes,
entry_count, user_name}`. **Every type is indexed** for Operations → Activity (shown there as
`timesheet` lines: who, whose timesheet, period, on behalf or not, reason). A submit on someone's behalf records both people: `actor_id` and
`staff_id` (`changes.on_behalf`).

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `submitted` | | | A finished period went to approval (the person's own, or a Manager's on their behalf): totals snapshotted, entries frozen |
| `approved` | | | Approved by someone who is neither the person nor the preparer (K1) |
| `reopened` | yes | | A submitted or approved period reopened: its entries are editable again |

Rules: an approval or reopening of your own timesheet is refused (403); so is approving one you
prepared. A repeated submit or approval is refused and records nothing. At a property with a single
Manager the Manager's own timesheet stays `submitted` (they can't approve it, nor can a Manager who
submitted it for them), until a second approver exists.

### housekeeping_events (`HousekeepingEvents`)

Rooms R1 (contract `specs/rooms-housekeeping-contract.md`, approved 2026-12-10). Subject `task_id`
(a cleaning task); `room_id` is a real column. A check-out opens a **Dirty** task inside its own
transaction (the actor is whoever checked the guest out; `changes.reservation_id`). The room's
cleanliness is derived from its tasks and never stored on the room: Dirty, Cleaning (optional),
Cleaned awaiting inspection, Ready; a room that never had a task shows none. Written by
`HousekeepingController` and the check-out, under a lock on the room row and then the task row
(lock order: reservation, room, task). Snapshot: `{task_id, room_id, room_number}`; `changes` holds
`status` before/after (and `assigned_to`, `inspection_waived`). **Only the exceptions are indexed**
for Operations → Activity (`sent_back`, `voided`) as lines `{type: 'housekeeping', event, room, reason, ...}`;
the routine steps are in the task's history.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `task_created` | | | A check-out opened a Dirty task (an existing Dirty task for the room is kept and records nothing) |
| `assigned` | | | The task was given to someone, or taken (`changes.assigned_to`) |
| `started` | | | Dirty → Cleaning (optional; fills `assigned_to` when empty) |
| `marked_clean` | | | Dirty or Cleaning → Cleaned; with inspection switched off the room is Ready at once (`changes.inspection_waived`) |
| `inspected` | | | Cleaned → Ready (a pass); never by the person who cleaned (403) |
| `sent_back` | yes | | A failed inspection: Cleaned → Dirty, the assignee kept; the reason says what was missed |
| `voided` | yes | | The task no longer applies |
| `reset_by_checkout` | | | A guest checked out of a room whose open task was Cleaned or Cleaning: back to Dirty, assignee kept (not a feed type) |

Rules: a repeated action is refused (409 on a stale version, 400 on a task already past that step) and
records nothing. One open task per room. The setting `inspection_required` (default yes) is a
`config_changes` row (entity `housekeeping_settings`, reason required); with it off a cleaned task
is marked `inspection_waived`, `inspected_by` stays empty and the room reads Ready. No grants exist
yet: until a role holds `rooms.housekeeping.*` nobody can use the endpoints.

### work_order_events (`WorkOrderEvents`)

Rooms R2 (contract `specs/rooms-housekeeping-contract.md`). Subject `work_order_id` (a repair or
problem to fix); `room_id` is a real column, empty for a common area (then the order has a
`location`). It is the why and who of a repair; it never changes a room's service status by itself.
Written by `WorkOrdersController`, under a lock on the room row (if any) and then the work order row
(lock order: reservation, room, work order). Snapshot: `{work_order_id, room_id, room_number, location,
title, priority}`; `changes` holds before/after. **Only the exceptions are indexed** for Operations →
Activity (`reported_urgent`, `voided`, `reopened`, `room_linked`) as lines `{type: 'work_order', event,
room, location, title, priority, reason, ...}`; the routine steps are in the
work order's history. An urgent report is recorded as `reported_urgent` instead of `reported`.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `reported` | | | A problem was reported (low or normal priority) |
| `reported_urgent` | | | An urgent problem was reported (feed) |
| `assigned` | | | The work order was given to someone holding `rooms.workorder.update` (`changes.assigned_to`) |
| `started` | | | Open → In progress (fills `assigned_to` when empty) |
| `updated` | | | Title, priority, description or place changed (`changes` before/after) |
| `completed` | | | Open or In progress → Done; never returns the room to service |
| `voided` | yes | | The work order no longer applies (feed) |
| `reopened` | yes | | A done or void work order is open again (feed) |
| `room_linked` | | | The room's service status was changed from the work order (`changes.room_event_id`, `changes.service_status`); the `room_events` row has its own reason (feed) |

Rules: a repeated action is refused (409 on a stale version, 400 on a work order already past that
step) and records nothing. No grants exist yet: until a role holds `rooms.workorder.*` nobody can
use the endpoints.

### stock_count_events (`StockCountEvents`)

Inventory, Stock Counts (contract `specs/stock-counts-contract.md` draft 4, approved by Alleth with HAG-14 item 6).
Subject `count_id` (a stock count); `inventory_item_id` is a real column on a line event. A count checks what is
on the shelf against what the system says; **a count never writes a quantity**: approving it posts one ordinary
`stock_movements` row per variance through `StockMovementsTable::record()` (`reference_type = 'stock_count'`,
`reference_id` = the count line, the approver on the movement). Written by `StockCountsController` under a lock on
the count row, then the items with a variance in ascending id (a deadlock with a sale answers 409 and posts nothing).
Snapshot: `{count_id, scope_category_id, started_by}`. **Only the exceptions are indexed** for Operations → Activity
(`rejected`, `voided`, `approved`) as lines `{type: 'stock_count', event, count_id, actor, counter, lines_total,
variance_lines, self_approved, reason}`; the routine steps are in the count's history.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `started` | | | A count was started and its lines made (`changes.lines`, `scope_category_id`) |
| `line_counted` | | | A line was counted or changed (`changes.counted` before/after, `expected`; the expected quantity is hidden from anyone who cannot approve while the count is open) |
| `submitted` | | | The counter handed the count over (every line counted) |
| `approved` | | | The variances were posted (`changes.items`: counted, expected, variance, reason category and text, `movement_id`; `skipped_deleted_items`; `self_approved` when the switch was off) (feed) |
| `rejected` | yes | | The approver sent it back to be recounted; the lines keep their entries (feed) |
| `voided` | yes | | The count no longer applies (feed) |

Rules: a repeated action is refused (409 on a stale version, 400 on a count already past that step) and records
nothing. One open or submitted count per property. The person who started, counted or submitted a count cannot
approve it (403) unless `approval_required` is off: that setting (default on) is a `config_changes` row (entity
`stock_count_settings`, reason required) and every self-approved count is flagged on its `approved` event. The
variance reasons (`damaged`, `expired`, `spoiled`, `lost`, `found`, `miscount`, `other`) are entered by the approver,
with the approve call.

### purchase_order_events (`PurchaseOrderEvents`)

Inventory, Purchasing A3 (contract `specs/purchasing-contract.md` draft 2, approved by Alleth with HAG-14 item 7b).
Subject `purchase_order_id`; `request_key` is a real column on a `received` event (unique per order: a repeated
receipt is answered and stocks nothing, P14). **Quantities only**: no price, no total, nothing that reaches Finance.
**A receipt never writes a quantity**: it posts one ordinary `stock_movements` row per line through
`StockMovementsTable::record()` (direction in, `reference_type = 'purchase_order_line'`, `reference_id` = the line,
the receiver on the movement; a reusable raises owned and shelf), and one append-only `purchase_order_receipts` row
per line (`quantity`, `movement_id`, `event_id`, `delivery_note`, `received_by`, `received_at`), so ordered vs
received is a sum of real columns. Written by `PurchaseOrdersController` under a lock on the order row, then its
lines in ascending id, then their items in ascending id (a deadlock with a sale answers 409 and posts nothing).
Snapshot: `{purchase_order_id, number, supplier_id, created_by}`. **Indexed for Operations → Activity**: `approved`,
`rejected`, `cancelled`, `received`, `closed_short`, as lines `{type: 'purchase_order', event, order_id, number,
label, supplier, lines_total, lines_received, self_approved, reason, actor, at}`; drafting steps are in the order's
history. Suppliers are configuration: `config_changes` entity `supplier`.

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `created` | | | A draft was created (`changes.number`, `supplier_id`, `lines`; `copied_from` and `left_out_deleted_items` when copied from a rejected order) |
| `edited` | | | A draft's supplier, expected date, note or lines changed (before/after; `lines` before and after in full). Its author becomes a preparer |
| `submitted` | | | The draft went for approval |
| `recalled` | | | The submitter took it back to draft before a decision (reason optional) |
| `approved` | | | The order may be received; lines frozen (`approval_required`, `self_approved`; the optional note as `reason`) (feed) |
| `rejected` | yes | | The approver turned it down; it is copied, never reopened (feed) |
| `cancelled` | yes | | Called off before anything was received (feed) |
| `received` | | | Goods arrived (`changes.lines`: line, item, quantity, `movement_id`; `unavailable` lines marked with their reason; `delivery_note`, `note`, `received_by_preparer`; `status` when every line is in) (feed) |
| `closed_short` | yes | | An approved order ended with lines short (`changes.short`) (feed) |

Rules: a repeated action is refused (409 on a stale version, 400 on an order already past that step) and records
nothing. The person who created, edited (any `edited` event) or submitted an order cannot approve it (403) unless
`approval_required` is off: that setting (default on, Property Owner only, `inventory.purchasing.configure`) is a
`config_changes` row (entity `purchasing_settings`, reason required) and every self-approved order is flagged on its
`approved` event. Over-receipt is refused (an excess is a separate stock adjustment with its reason). A line whose
item was deleted after approval is marked unavailable (reason) in a receipt; the order then ends `closed_short`. A
draft's lines may be changed or removed (the `edited` event keeps every before and after); from submission on they
are never changed, and orders, receipts and events are never deleted.

### overtime_events (`OvertimeEvents`)

Staff, Overtime filing OT1 (contract `specs/overtime-filing-design-review.md` sections 4, 13 and 14, approved by Alleth
with HAG-14 item 8). Subject `overtime_request_id`; `staff_id` (the person it is about), `work_date` and `hours` are
real columns. **Hours only**: no rate, no pay, nothing that reaches Finance. `overtime_requests` holds the current state;
the history is this ledger. One active request (pending or approved) per person per day. Written under a lock on the
person's `users` row, then the request, then the timesheet row. Nobody decides their own request or one they filed on
someone's behalf. `approved_automatically` (`source = system`) happens only when the property's approval switch is off:
`changes.responsible` names the filer and the request is flagged `auto_approved`. Snapshot: `{overtime_request_id,
staff_id, work_date, hours, filed_by}`. **Indexed for Operations → Activity**: `filed_on_behalf`, `approved`,
`approved_automatically`, `declined`, `revoked`, as lines `{type: 'overtime', event, staff, work_date, hours, reason,
auto, actor}`; filing, withdrawing and expiring are in the request's history. Settings are configuration: `config_changes`
entity `overtime_setting`. The approved overtime at each timesheet submit is kept in the append-only
`timesheet_overtime_snapshots` (by submission number). The events are written from OT2 on. `expired` is written by the system job `bin/cake overtime_expire` (OT3); the snapshots are written by a timesheet submit (OT3).

| Event type | Requires reason | Reason grace | Recorded when |
|---|---|---|---|
| `filed` | | | The person filed their own request (the request carries their `note`) |
| `filed_on_behalf` | yes | | A Manager filed it for someone (a forgotten request); never for themselves (feed) |
| `approved` | | | An approver approved it (feed) |
| `approved_automatically` | | | The system approved it because approval is switched off (`changes.responsible` = the filer) (feed) |
| `declined` | yes | | An approver turned it down; it can be filed again as a new request (feed) |
| `withdrawn` | | | The person took back their own pending request |
| `revoked` | yes | | An approval taken back while the period is open (feed) |
| `expired` | | | A pending request ran past the filing window (the system; nothing else ends it) |

## Retention (final review G5)

Approved 2026-10-09 as P1–P6. `App\Privacy\RetentionRoutine` (`bin/cake retention [--dry-run]
[--property N]`, run daily by a Railway cron job; each deploy logs a dry run) clears personal values
once their period has passed and **never removes an event**: its type, actor, role, time, reason,
request id and which fields changed all stay.

| Policy | Values cleared | After |
|---|---|---|
| `access_device_details` | `access_events.user_agent`, `client_address` | 12 months (A11) |
| `guest_contact_values` | phone, email, address, nationality in `guest_events.changes` (keys kept) | 24 months (P1) |

Not cleared: supplier contact values in `config_changes` (kept for the audit trail, purchasing Q8, Alleth,
HAG-14 item 7b), guest names (P2), current guest records (P3, a separate proposal), Senior/PWD names and
ID numbers (P4: tax records; the retention period is to be confirmed with the accountant), staff
identity. A cleared event's `redacted_at` says when, telling "recorded and later cleared" from
"never recorded". This is the one sanctioned change to an append-only ledger: the routine writes
through the connection, so ordinary saves stay refused. Each policy of each run, dry runs included,
is one append-only `retention_runs` row (cutoff, rows cleared, request id). Idempotent and batched.

## Planned

Membership ends (`membership_ended`) arrive with Phase 3's multi-property memberships; until then
leaving a property is deactivating the account.
