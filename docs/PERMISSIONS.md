# Permission catalog

The source of truth for **Permissions Phase 1** (build step 4). It was taken from the role checks
in the code on 2026-10-03, so the grants below reproduce today's behavior exactly. Once
`App\Auth\Permissions` exists, the code becomes authoritative and a test keeps this file in step
with it.

**Phase 2 (build step 10b, part 1):** the grants live in data. `roles` holds the two presets
(stored codes `admin` and `receptionist`, never renamed), `role_permissions` their grants, seeded
from `Permissions::ROLE_GRANTS` (which stays as the presets' definition; `MembershipsApiTest`
fails if the data drifts from it), and `property_memberships` who holds which role where. A request's
property and permissions come from the person's active membership (`App\Auth\AccessResolver`), or
from the platform flag. A grant is added by a migration (`MembershipImport::seedRoles()` adds only
what's missing) until Phase 3 makes roles editable.

## Permission design rules

Approved 2026-10-03. They explain the catalog; follow them when you add to it.

- **A permission answers "may I do this?" Scope answers "where may I do it?"** The two are
  checked separately: `authorize()` never replaces `scopeToProperty()` / `effectivePropertyId()`.
- **A permission never implies property access.** Holding `finance.invoice.settle` lets you settle
  invoices at a property you already belong to, nowhere else. "No property" never means "all
  properties" outside explicit platform permissions.
- **Deny by default.** Every API action calls `authorize()`. The only exceptions are
  `POST /auth/login`, `GET /auth/me`, `POST /auth/logout` and `GET /auth/sign-ins` (your own access
  history, step 10). A user whose role isn't in the map holds nothing.
- **View and change are separate permissions** (`view` vs `manage`/`settle`/…).
- **Names are `module.resource.action`** and follow the process's **future owning module** (the
  ownership table in CLAUDE.md), not today's screen. Once stored (Phase 2), a name never changes,
  even if screens move.
- **Start coarse.** `manage` covers create/update/delete. Split only when a real role needs the
  difference, never in advance.
- **Explicit lists, no wildcards.** Definitions live in code (`App\Auth\Permissions`); from Phase 2
  the grants live in data.
- **Elevated permissions need accountability support.** They will require a reason once the event
  foundation exists (steps 5–8). In Phase 1 this is only a flag.
- **New modules define their permissions before implementation**, as part of the design review:
  catalog rows, endpoint map rows and access-matrix probes land with the first endpoint.
- **Gates are on actions, not routes.** A check inside the action covers every route to it. The
  API scope has no catch-all routes (removed in G8): an action is reachable only through a named
  route below, and every named route has an access-matrix probe.
- **Screens combine permission, scope and context, never permission alone.** A Hub tile or route
  opens for a person in its scope (platform or property) who holds its permission
  (`frontend/src/nav.js`, `canOpen()`). The Platform Owner holds some hotel permissions today and
  still sees only platform screens.
- **Business rules stay business rules.** State locks, separation of duties and the staff
  hierarchy are not permissions (see "Rules that stay outside permissions").

Holders: **PO** = Platform Owner (`owner`), **M** = Manager (`admin`), **FD** = Front Desk Staff
(`receptionist`), **HK** Housekeeping, **MT** Maintenance, **CA** Cashier (the catalog's "POS Cashier"),
**SK** Storekeeper, **AC** Accountant, **OW** Property Owner (`property_owner`). **The Property Owner holds
everything M holds plus `staff.manager.oversee` and `inventory.purchasing.configure`**, derived in code from the
Manager's set, so a row listing M also means the Property Owner and only those two rows list OW. Because it is a strict superset of the
Manager, a Manager can never manage or assign it (`StaffHierarchy`). Until step 10b the Platform Owner also held 24 hotel permissions (marked †) only
because those endpoints had no check, or checked `owner, admin` (F3, `BACKLOG.md`). Since 10b the
platform flag grants only what PO holds below: the platform, the properties' records and their
Managers (`staff.account.*`, kept: managing Managers was always theirs), and support access.
Hotel data is reached only through a **support session** (A6): read-only, one property, a reason,
60 minutes, every request recorded, shown to the Manager; during it the Platform Owner holds the
Manager preset's view permissions (`Permissions::supportGrants()`) and nothing that changes data.

Future roles (Phase 3, examples): Property Owner, Accountant, POS Cashier, Housekeeping,
Maintenance, Storekeeper. A multi-property Manager isn't a role: it's a Manager membership at
several properties.

## Catalog

| Permission | Current holders | Future holders | Elevated | Owning module |
|---|---|---|---|---|
| `platform.dashboard.view` | PO | Platform Owner (platform flag) | | Platform |
| `platform.property.manage` | PO | Platform Owner (platform flag) | | Platform |
| `platform.support_access.start` | PO | Platform Owner (platform flag) | yes | Platform |
| `platform.enforcement.manage` | PO | Platform Owner (platform flag) | yes | Platform |
| `platform.role.manage` | PO | Platform Owner (platform flag) | yes | Platform |
| `operations.today.view` | M, FD | Manager, Front Desk, Property Owner, Housekeeping, Maintenance | | Operations |
| `operations.staff.view` | M | Manager, Property Owner | | Operations |
| `finance.collections.view` | M, FD, CA, AC | Manager, Front Desk, Accountant, Property Owner, POS Cashier | | Finance |
| `finance.collections.view_range` | M, AC | Manager, Accountant, Property Owner | | Finance |
| `finance.analytics.view` | M, AC | Manager, Accountant, Property Owner | | Finance |
| `finance.invoice.view` | M, FD, AC | Manager, Front Desk, Accountant, Property Owner | | Finance |
| `finance.invoice.settle` | M, FD, AC | Manager, Front Desk, Accountant | | Finance |
| `finance.invoice.reverse` | M, AC | Manager, Accountant | yes | Finance |
| `finance.invoice.refund` | M, AC | Manager, Accountant | yes | Finance |
| `finance.invoice.void_request` | M, AC | Manager, Accountant, Property Owner | | Finance |
| `finance.invoice.void_approve` | M | Manager, Property Owner (never the Accountant) | yes | Finance |
| `finance.invoice.void_view` | M, AC | Manager, Accountant, Property Owner | | Finance |
| `finance.receipt_series.manage` | M, AC | Manager, Accountant | | Finance |
| `finance.collections.export` | M, AC | Manager, Accountant, Property Owner | | Finance |
| `finance.invoice.export` | M, AC | Manager, Accountant | | Finance |
| `finance.deposit.record` | M, FD, AC | Manager, Front Desk, Accountant | | Finance |
| `finance.deposit.refund` | M, AC | Manager, Accountant | yes | Finance |
| `finance.deposit.backdate` | M, AC | Manager, Accountant | yes | Finance |
| `finance.deposit.void` | M, AC | Manager, Accountant | yes | Finance |
| `front_desk.reservation.view` | M, FD, CA, AC | Manager, Front Desk, Accountant, Property Owner, POS Cashier | | Front Desk |
| `front_desk.reservation.manage` | M, FD | Manager, Front Desk | | Front Desk |
| `front_desk.reservation.backdate` | M | Manager | yes | Front Desk |
| `front_desk.reservation.correct` | M | Manager | yes | Front Desk |
| `front_desk.reservation.delete` | M | Manager | yes | Front Desk |
| `front_desk.reservation.export` | M | Manager | | Front Desk |
| `guests.guest.view` | M, FD, CA | Manager, Front Desk, POS Cashier, Property Owner | | Guests |
| `guests.guest.manage` | M, FD, CA | Manager, Front Desk, POS Cashier | | Guests |
| `guests.guest.export` | M | Manager | | Guests |
| `guests.guest.view_history` | M | Manager, Property Owner | | Guests |
| `guests.guest.merge` | M | Manager, Property Owner | yes | Guests |
| `guests.guest.unmerge` | M | Manager, Property Owner | yes | Guests |
| `pos.sale.view` | M, FD, CA, AC | Manager, Front Desk, POS Cashier, Accountant, Property Owner | | POS |
| `pos.sale.manage` | M, FD, CA | Manager, Front Desk, POS Cashier | | POS |
| `pos.sale.cancel_paid` | M | Manager | yes | POS |
| `pos.menu.manage` | M | Manager | | POS |
| `rooms.room.view` | M, FD, HK, MT | Manager, Front Desk, Housekeeping, Maintenance, Property Owner | | Rooms |
| `rooms.room.update_status` | M, FD, MT | Manager, Front Desk, Housekeeping, Maintenance | | Rooms |
| `rooms.room.remove_from_service` | M | Manager | | Rooms |
| `rooms.room.view_history` | M | Manager, Property Owner | | Rooms |
| `rooms.housekeeping.view` | M, FD, HK, MT | Manager, Front Desk, Housekeeping, Maintenance, Property Owner |  | Rooms |
| `rooms.housekeeping.clean` | M, FD, HK | Manager, Front Desk, Housekeeping |  | Rooms |
| `rooms.housekeeping.assign` | M | Manager |  | Rooms |
| `rooms.housekeeping.inspect` | M | Manager |  | Rooms |
| `rooms.housekeeping.send_back` | M | Manager | yes | Rooms |
| `rooms.housekeeping.void` | M | Manager | yes | Rooms |
| `rooms.housekeeping.view_history` | M | Manager, Property Owner |  | Rooms |
| `rooms.workorder.view` | M, FD, HK, MT | Manager, Front Desk, Housekeeping, Maintenance, Property Owner |  | Rooms |
| `rooms.workorder.report` | M, FD, HK, MT | Manager, Front Desk, Housekeeping, Maintenance |  | Rooms |
| `rooms.workorder.update` | M, MT | Manager, Maintenance |  | Rooms |
| `rooms.workorder.void` | M | Manager | yes | Rooms |
| `rooms.workorder.view_history` | M | Manager, Property Owner |  | Rooms |
| `inventory.item.view` | M, FD, SK | Manager, Front Desk, Storekeeper, Property Owner | | Inventory |
| `inventory.item.manage` | M, SK | Manager, Storekeeper | | Inventory |
| `inventory.category.manage` | M, SK | Manager, Storekeeper | | Inventory |
| `inventory.stock.adjust` | M, SK | Manager, Storekeeper | | Inventory |
| `inventory.count.view` | M, SK | Manager, Storekeeper, Property Owner | | Inventory |
| `inventory.count.start` | M, SK | Manager, Storekeeper | | Inventory |
| `inventory.count.submit` | M, SK | Manager, Storekeeper | | Inventory |
| `inventory.count.approve` | M | Manager | | Inventory |
| `inventory.count.view_history` | M | Manager, Property Owner | | Inventory |
| `inventory.count.configure` | M | Manager | yes | Inventory |
| `inventory.purchasing.view` | M, SK | Manager, Storekeeper, Property Owner | | Inventory |
| `inventory.purchasing.order` | M, SK | Manager, Storekeeper, Property Owner | | Inventory |
| `inventory.purchasing.approve` | M | Manager, Property Owner | yes | Inventory |
| `inventory.purchasing.receive` | M, SK | Manager, Storekeeper, Property Owner | | Inventory |
| `inventory.purchasing.cancel` | M | Manager, Property Owner | yes | Inventory |
| `inventory.purchasing.view_history` | M | Manager, Property Owner | | Inventory |
| `inventory.purchasing.configure` | OW | Property Owner | yes | Inventory |
| `inventory.supplier.manage` | M | Manager, Property Owner | | Inventory |
| `settings.property.view` | PO, M, FD, HK, MT, CA, SK, AC | every property role | | Settings |
| `settings.configuration.view` | M, FD | Manager, Front Desk, Property Owner | | Settings |
| `settings.room.manage` | M | Manager | | Settings |
| `settings.room_rate.manage` | M | Manager | | Settings |
| `settings.promo_rate.manage` | M | Manager | | Settings |
| `settings.extra_charge.manage` | M | Manager | | Settings |
| `settings.change_log.view` | M | Manager, Property Owner | | Settings |
| `settings.role.view` | M | Manager, Property Owner | | Settings |
| `settings.deposit_rule.manage` | M | Manager | yes | Settings |
| `settings.reservation_rule.manage` | M | Manager | yes | Settings |
| `settings.payroll.view` | M | Manager, Property Owner | | Settings |
| `settings.payroll.edit` | M | Manager | yes | Settings |
| `settings.housekeeping.manage` | M | Manager | yes | Settings |
| `settings.overtime.edit` | none | none yet (future: the Property Owner only, never the Manager set; OT4 grant, approved by Alleth with HAG-14 item 8a) | yes | Settings |
| `staff.account.view` | PO, M | Manager, Property Owner | | Staff |
| `staff.account.manage` | PO, M | Manager | | Staff |
| `staff.access_history.view` | M | Manager, Property Owner | | Staff |
| `staff.time.clock` | M, FD, HK, MT, CA, SK, AC | every property role | | Staff |
| `staff.time.view` | M, FD, HK, MT, CA, SK, AC | every property role | | Staff |
| `staff.time.view_all` | M | Manager, Property Owner | | Staff |
| `staff.time.correct` | M | Manager | yes | Staff |
| `staff.timesheet.approve` | M | Manager, Property Owner | | Staff |
| `staff.overtime.file` | none | none yet (future: every property role that clocks; own requests only; OT4) | | Staff |
| `staff.overtime.view` | none | none yet (future: every property role; own requests only; OT4) | | Staff |
| `staff.overtime.view_all` | none | none yet (future: Manager, Property Owner; OT4) | | Staff |
| `staff.overtime.approve` | none | none yet (future: Manager, Property Owner; never your own request; OT4) | | Staff |
| `staff.overtime.file_on_behalf` | none | none yet (future: Manager, Property Owner; never for yourself; reason; OT4) | | Staff |
| `staff.manager.oversee` | OW | Property Owner | yes | Staff |

97 permissions: 3 platform, 94 property. The starter roles (Property Owner, Housekeeping, Maintenance, Cashier,
Storekeeper, Accountant) and the thirteen Rooms grants (Manager all, Front Desk four) are seeded by the one
migration `SeedStarterRolesAndRoomsGrants` (`RoleDefinitions::grant()`, approved by Alleth, HAG-14 item 6).
`staff.manager.oversee` is a tier marker with no endpoint of its own: Void & Reissue and the timesheet rule will
read it. It is elevated, held only by the Property Owner, and refused for custom roles (`RoleDefinitions`).
The six `inventory.count.*` permissions (Stock Counts, contract `specs/stock-counts-contract.md` draft 4, approved by
Alleth with HAG-14 item 6) are granted by the migration `SeedStockCountGrants`: the Manager all six, the Storekeeper
view, start and submit. The Property Owner holds whatever the Manager holds (it is derived), so it holds all six too.
Approving is never your own count (the person who started, counted or submitted it), unless the Manager has
switched `approval_required` off in `PUT /stock-count-settings` (audited, `inventory.count.configure`).
The eight purchasing permissions (A3, contract `specs/purchasing-contract.md` draft 2, approved by Alleth with
HAG-14 item 7b) are granted by the migration `SeedPurchasingGrants`: the Manager seven (all but `configure`), the
Storekeeper view, order and receive, the Property Owner all eight. `approve`, `cancel` and `configure` are elevated.
Nobody approves a purchase order they created, edited or submitted (403), unless the Property Owner has switched
`approval_required` off in `PUT /purchasing-settings` (audited, `inventory.purchasing.configure`, Property Owner
only, P15); the approval is then flagged `self_approved`. Quantities only: nothing in purchasing touches money.

## Endpoint map

| Endpoint (action) | Permission | Notes |
|---|---|---|
| `GET /platform/dashboard` | `platform.dashboard.view` | |
| `POST /properties`, `PATCH/PUT /properties/{id}` | `platform.property.manage` | `POST` with `manager` (the property's first Manager, same transaction) also needs `staff.account.manage` |
| `GET /properties` | `settings.property.view` | Staff see their own property only; the Platform Owner sees all, with Managers (scope, not permission) |
| `GET /operations/today` | `operations.today.view` | Staff and activity sections only with `operations.staff.view` |
| `GET /operations/activity` | `operations.staff.view` | |
| `GET /finance/collections` | `finance.collections.view` | A month or date range also needs `finance.collections.view_range` |
| `GET /finance/summary`, `GET /finance/seasonality` | `finance.analytics.view` | |
| `GET /invoices`, `GET /invoices/{id}`, `GET /receipt-series` | `finance.invoice.view` | Booklets are listed to settle against |
| `POST /invoices/{id}/settle` | `finance.invoice.settle` | Locked, recorded once; a second settle is 400. A replacement invoice (Void & Reissue) that settles below zero also returns the overpayment: it needs `finance.invoice.refund` too (403 "Ask a Manager to settle it."), a `method` and a `reason` |
| `POST /reservations/{id}/reverse-room-charge` | `finance.invoice.reverse` | Front Desk's Reverse room charge: needs `reason`; open invoice only |
| `POST /invoices/{id}/lines/{lineId}/reverse` | `finance.invoice.reverse` | Needs `reason`; open invoices only (build step 6) |
| `POST /invoices/{id}/void-request` | `finance.invoice.void_request` | Needs `reason` (15+ characters) and `intended_total` (the difference is worked out by the server); a settled room-charge invoice with no request pending (Void & Reissue VN1). |
| `POST /invoices/{id}/void-withdraw` | `finance.invoice.void_request` | Needs `reason` (5+); only the person who asked |
| `GET /invoice-voids` | `finance.invoice.void_view` (or `void_approve`) | Pending and history; each row says what the caller could do (`my_basis`) |
| `GET /invoice-voids/review` | `finance.invoice.void_approve` | The Needs-review list (V8): self-approved voids, a peer after the wait, the approver settling the replacement, OTHER declarations, a difference that is not the approved one, requests pending past 3 days. Counts and items; Manager and Property Owner once granted |
| `POST /invoice-voids/{id}/approve`, `POST /invoice-voids/{id}/reject` | `finance.invoice.void_approve` | Elevated (reason; 15+ and `confirm_self_approval` when approving your own). Approve voids the invoice and opens its replacement in one transaction; the order is HIGHER, then PEER (after 3 days if a higher approver exists), then self (flagged). |
| `POST /invoices/{id}/refund` | `finance.invoice.refund` | Needs `reason`, `amount`, `method`; settled invoices only, up to what was paid (applied deposits included) less earlier refunds; a repeated `refund_key` is 409 (build step 7c) |
| `POST/PATCH/PUT/DELETE /receipt-series…` | `finance.receipt_series.manage` | |
| `POST /reservations/{id}/deposits` (and `deposit` on `POST /reservations`) | `finance.deposit.record` | Online or Direct Booking, booked or checked in; booklets registered; never more than the quoted total; a repeated `deposit_key` is 409. Not kept in read-only |
| `POST /deposits/{id}/refund` | `finance.deposit.refund` | Needs `reason`, `amount`, `method`, `refund_key`; a retained deposit, or a held one in full. Kept in read-only |
| `received_date` earlier than today (with a deposit, either way above) | `finance.deposit.backdate` | Needs `received_reason`; within the property's deposit date rules. Not kept in read-only |
| `POST /deposits/{id}/void` | `finance.deposit.void` | Needs `reason`; a held deposit dated a day the rules still open. Not kept in read-only |
| `GET /deposit-date-check` | `finance.deposit.record` | Whether a received date is allowed; covering exports (any day) shown to those who may backdate. `for=void` needs `finance.deposit.void` instead |
| `GET /deposit-date-rules` | `settings.configuration.view` | |
| `PATCH /deposit-date-rules` | `settings.deposit_rule.manage` | Needs `reason`; recorded in `config_changes`. Not kept in read-only |
| `GET /reservations`, `GET /reservations/stats`, `GET /reservations/{id}` | `front_desk.reservation.view` | |
| `GET /reservation-rules` | `front_desk.reservation.view` | How long a booking may be held; no names of who changed it |
| `PATCH /reservation-rules` | `settings.reservation_rule.manage` | Needs `reason`; recorded in `config_changes`. Not kept in read-only |
| `GET /time-settings` | `settings.payroll.view` | Break settings and the pay period (Time keeping T1) |
| `PUT /time-settings` | `settings.payroll.edit` | Needs `reason`; recorded in `config_changes` (`time_settings`, `pay_period`). Not kept in read-only |
| `PUT /time-settings/overtime-approval` | `settings.overtime.edit` | Whether overtime needs approval (default on); needs `reason`; the Property Owner only once granted; recorded in `config_changes` (`overtime_setting`). Not kept in read-only. The filing window and daily threshold are saved by `PUT /time-settings` (`settings.payroll.edit`) |
| `GET /overtime` | `staff.overtime.view` (own) or `staff.overtime.view_all` (everyone's) | Hours only. With only `view`, your own; someone else's `staff_id` is 403. Held by no role yet (grants are OT4) |
| `GET /overtime/day` | `staff.overtime.file` | Your own day. Another person's day (`staff_id`) needs `staff.overtime.file_on_behalf` or `staff.overtime.view_all` (`staff.overtime.view` never reaches another person); another property's person is 404 |
| `POST /overtime`, `POST /overtime/{id}/withdraw` | `staff.overtime.file` | Your own request only. Not in read-only |
| `POST /overtime/file-on-behalf` | `staff.overtime.file_on_behalf` | Never for yourself; needs `reason`. Not in read-only |
| `POST /overtime/{id}/approve`, `POST /overtime/{id}/decline`, `POST /overtime/{id}/revoke` | `staff.overtime.approve` | Never your own request, never one you filed on someone's behalf (403); decline and revoke need `reason`; refused inside a submitted or approved period. Not in read-only |
| `GET /overtime/{id}/history` | `staff.overtime.view` (own) or `staff.overtime.view_all` | The request's events |
| `GET /pay-periods` | `staff.time.view` | The periods the property's pay-period schedule cuts; nothing before a schedule is set |
| `GET /time/status` | `staff.time.view` | Your open entry here, whether you are on a break, the break settings and the hotel timezone |
| `POST /time/clock-in` | `staff.time.clock` | Your own, at the server's time (a time in the body is 422). One open entry across all properties. Not in read-only |
| `POST /time/clock-out`, `POST /time/break-end` | `staff.time.clock` | Your own; **wind-down**: allowed in read-only (a clock-out then ends an open break) |
| `POST /time/break-start` | `staff.time.clock` | Your own, only where a Manager turned breaks on. Not wind-down |
| `GET /time-entries`, `GET /time-entries/{id}`, `GET /time-entries/{id}/history` | `staff.time.view` | Your own; anyone's at the property with `staff.time.view_all` (403 otherwise); another property's is 404 |
| `POST /time-entries`, `PATCH /time-entries/{id}`, `POST /time-entries/{id}/void` | `staff.time.correct` | Needs `reason`; **never your own entry** (K1); a submitted or approved period refuses them. **Wind-down**: only a `PATCH` of `clocked_out_at` alone on an open entry works in read-only |
| `GET /timesheets`, `GET /timesheets/{user_id}/{period_start}`, `…/history` | `staff.time.view` | Your own; anyone's with `staff.time.view_all` (403 otherwise); a leaver stays visible for the periods they belonged |
| `POST /timesheets/{user_id}/{period_start}/submit` | `staff.time.clock` (yourself) or `staff.timesheet.approve` (someone else) | A finished period only; records both people when on someone's behalf. Not in read-only |
| `POST …/approve`, `POST …/reopen` | `staff.timesheet.approve` | **Never your own** (K1); approve is refused for whoever prepared the submit; reopen needs `reason` |
| `POST /reservations/{id}/rebook` | `front_desk.reservation.manage` | Needs `reason`; only a booking holding a deposit. Not wind-down |
| `GET /reservations/{id}/no-show`, `POST /reservations/{id}/no-show` | `front_desk.reservation.manage` | Only a booking, from its check-in date; needs `reason` when posted charges are reversed. Not wind-down |
| `POST /reservations`, `PATCH/PUT /reservations/{id}` (a booking), `POST /reservations/{id}/{transition}`, `POST /reservations/{id}/post-room-charge`, `POST /reservations/{id}/booking-reference` | `front_desk.reservation.manage` | |
| Booking or moving a check-in before today | `front_desk.reservation.backdate` | Rule kept: a walk-in without it is forced to today, not refused. Needs `reason` (step 8) |
| Editing a checked-in/checked-out stay | `front_desk.reservation.correct` | Refused with **400**, not 403, today; Phase 1 keeps the status code. Needs `reason` (step 8) |
| `DELETE /reservations/{id}` | `front_desk.reservation.delete` | Soft delete; needs `reason` (step 8) |
| `GET /guests`, `/guests/stats`, `/guests/{id}`, `POST /guests/search`, `POST /guests/match` | `guests.guest.view` | Search text and match details travel in the body, never the URL (G5, P6); `GET /guests?q=` is refused (G8) |
| `POST /guests`, `PATCH/PUT /guests/{id}` | `guests.guest.manage` | Recorded in `guest_events` (G3). Creating despite look-alike guests (`force`) and renaming need `reason`; an edit that changes nothing is 400 |
| `GET /food-orders`, `GET /food-orders/{id}`, `GET /food-menu-items` | `pos.sale.view` | |
| `POST /food-orders`, `/food-orders/{id}/serve`, `/food-orders/{id}/cancel` | `pos.sale.manage` | Cancelling a served and paid order also needs `pos.sale.cancel_paid`; `refund: {returned, method}` records money returned for a paid sale (needs `reason`) |
| `POST /food-orders/{id}/refund` | `pos.sale.cancel_paid` | Money returned for a paid sale cancelled earlier with no refund on record: needs `reason`, `method`; once (build step 7c) |
| `POST/PATCH/PUT/DELETE /food-menu-items…` | `pos.menu.manage` | |
| `GET /rooms` | `rooms.room.view` | |
| `POST /rooms/{id}/service` | `rooms.room.update_status` | Service availability (G4): `service_status` (in_service \| maintenance \| out_of_service) and `reason`. Starting maintenance and taking a room out of service need a reason; out of service, and back from it, also need `rooms.room.remove_from_service` (Managers). Recorded in `room_events` |
| `GET /rooms/{id}/history` | `rooms.room.view_history` | A room's service history (G4, R1): before, after, who, why, request id. Managers only |
| `GET /housekeeping/board`, `/housekeeping/tasks`, `/housekeeping/tasks/{id}`, `GET /housekeeping-settings` | `rooms.housekeeping.view` | Rooms R1. Room numbers and dates only, never a guest. |
| `GET /housekeeping/tasks/{id}/history` | `rooms.housekeeping.view_history` | Managers |
| `GET /housekeeping/assignees` | `rooms.housekeeping.assign` (or `.clean`) | People at this property who hold `.clean` |
| `POST /housekeeping/tasks/{id}/assign` | `rooms.housekeeping.assign` (yourself: `.clean`) | The person must hold `.clean` here (400 otherwise); needs `version` |
| `POST /housekeeping/tasks/{id}/start`, `/clean` | `rooms.housekeeping.clean` | Not on a task assigned to someone else unless you hold `.assign`. Not kept in read-only |
| `POST /housekeeping/tasks/{id}/inspect` | `rooms.housekeeping.inspect` | **Never the person who cleaned it** (403) |
| `POST /housekeeping/tasks/{id}/send-back`, `/void` | `rooms.housekeeping.send_back`, `rooms.housekeeping.void` | Need `reason` |
| `GET /work-orders`, `/work-orders/{id}` | `rooms.workorder.view` | Rooms R2. A repair or problem for a room or a common area; room numbers only, never a guest. |
| `GET /work-orders/{id}/history` | `rooms.workorder.view_history` | Managers |
| `POST /work-orders` | `rooms.workorder.report` | `room_id` or a `location`, `title`, `priority` (an urgent one reaches Activity) |
| `PATCH /work-orders/{id}`, `POST /work-orders/{id}/assign`, `/start`, `/complete` | `rooms.workorder.update` | Need `version`. The assignee must hold `.update` here (400 otherwise). Completing never returns a room to service |
| `GET /work-orders/assignees` | `rooms.workorder.update` | People at this property who hold `.update` |
| `POST /work-orders/{id}/void`, `/reopen` | `rooms.workorder.void` | Need `reason` |
| `POST /work-orders/{id}/link-service` | `rooms.workorder.update` and `rooms.room.update_status` | Changes the room's service status through the same code as `POST /rooms/{id}/service` (out of service also needs `rooms.room.remove_from_service`, a reason where that asks for one) and keeps a pointer to the `room_events` row |
| `PUT /housekeeping-settings` | `settings.housekeeping.manage` | Needs `reason`; recorded in `config_changes` (`housekeeping_settings`) |
| `PATCH/PUT /rooms/{id}` | `rooms.room.update_status` | Changing number or type needs `settings.room.manage`. Occupancy can't be set by hand since G4 (R4): a different `status` is 400; service goes through `POST /rooms/{id}/service` |
| `POST /rooms`, `DELETE /rooms/{id}` | `settings.room.manage` | |
| `GET /inventory-items`, `/inventory-items/{id}`, `/inventory-categories`, `/stock-movements` | `inventory.item.view` | |
| `POST/PATCH/PUT/DELETE /inventory-items…` | `inventory.item.manage` | |
| `POST /inventory-categories`, `DELETE /inventory-categories/{id}` | `inventory.category.manage` | |
| `POST /stock-movements` | `inventory.stock.adjust` | POS and check-in stock changes go through `StockMovementsTable::record()` under the POS permission, not this one |
| `GET /stock-counts`, `/stock-counts/{id}`, `GET /stock-count-settings` | `inventory.count.view` | Inventory. A counter never sees the expected quantity or a difference while the count is open (blind counting is a deterrent, not a control) |
| `POST /stock-counts`, `PUT /stock-counts/{id}/lines/{itemId}` | `inventory.count.start` | One open count per property (409). A line needs its `version`; no reason fields |
| `POST /stock-counts/{id}/submit` | `inventory.count.submit` | Every line counted (400 otherwise) |
| `POST /stock-counts/{id}/approve`, `/reject`, `/void` | `inventory.count.approve` | **Approve is never your own count** (403) unless the switch is off; `reasons` travel with the approve call; reject and void need a `reason`. Posts one stock movement per variance |
| `GET /stock-counts/{id}/history` | `inventory.count.view_history` | Who counted, approved or sent it back, and why |
| `PUT /stock-count-settings` | `inventory.count.configure` | Needs `reason`; recorded in `config_changes` (`stock_count_settings`) |
| `GET /suppliers`, `GET /purchase-orders`, `/purchase-orders/{id}`, `GET /purchasing-settings` | `inventory.purchasing.view` | Inventory. Another property's supplier or order is 404 |
| `POST /suppliers`, `PUT /suppliers/{id}`, `DELETE /suppliers/{id}` | `inventory.supplier.manage` | Audited in `config_changes` (`supplier`); delete needs `reason` and is refused once the supplier has orders (deactivate instead) |
| `POST /purchase-orders`, `PUT /purchase-orders/{id}`, `POST /purchase-orders/{id}/submit`, `/recall`, `/copy` | `inventory.purchasing.order` | Edit a draft only (`version`, 409 stale); recall is the submitter's, before a decision; copy makes a rejected order a new draft |
| `POST /purchase-orders/{id}/approve`, `/reject` | `inventory.purchasing.approve` | **Never an order you created, edited or submitted** (403) unless `approval_required` is off; reject needs `reason` |
| `POST /purchase-orders/{id}/receive` | `inventory.purchasing.receive` | Approved orders only; over-receipt refused; one `record()` per line; a repeated `key` stocks nothing |
| `POST /purchase-orders/{id}/cancel`, `/close` | `inventory.purchasing.cancel` | Need `reason`. Cancel only before anything is received; close ends a part-received order short |
| `GET /purchase-orders/{id}/history` | `inventory.purchasing.view_history` | Who ordered, approved, received, cancelled, and why |
| `PUT /purchasing-settings` | `inventory.purchasing.configure` | Property Owner only; needs `reason`; recorded in `config_changes` (`purchasing_settings`) |
| `GET /room-rates`, `/promo-rates`, `/booking-sources`, `/extra-charges` | `settings.configuration.view` | Read by the booking form |
| `POST/PATCH/PUT /room-rates…` | `settings.room_rate.manage` | |
| `POST/PATCH/PUT/DELETE /promo-rates…` | `settings.promo_rate.manage` | |
| `POST/PATCH/PUT/DELETE /extra-charges…` | `settings.extra_charge.manage` | |
| `GET /config-changes` | `settings.change_log.view` | The configuration change log (step 9): the property's changes, property records excepted |
| `GET /platform/property-changes` | `platform.property.manage` | Changes to property records (fee, subscription, name), step 9 |
| `GET /platform/enforcement` | `platform.dashboard.view` | The subscription-enforcement phase, ceiling, phase in force, preview (properties per stage, per phase) and history (G6) |
| `POST /platform/enforcement` | `platform.enforcement.manage` | Change the phase (G6): `phase` and `reason`; one step forward or any step back; recorded in `platform_setting_events` |
| `GET /reservations/{id}/price` | `front_desk.reservation.view` | Where a booking's price comes from (step 9); who changed the configuration is named only with `settings.change_log.view` |
| `GET /users` | `staff.account.view` | |
| `POST /users`, `PATCH/PUT /users/{id}`, `POST /users/{id}/reset-password` | `staff.account.manage` | Rules kept: who may manage whom (below). Deactivating, reactivating and resetting someone else's password need a reason; changing your own needs your current password (step 10). `role` (Manager ↔ Front Desk Staff) only from the Platform Owner, with a reason; it ends the person's session (step 10b). Since 3c-2 `role_id` names any non-archived property role; a custom role only from the Platform Owner, at creation or as a role change (C-D1), and a role change ends the membership and starts a new one (C-D7) |
| `GET /users/{id}/access-history` | `staff.access_history.view` | A staff member's access history (step 10), for the staff you manage |
| `POST /platform/support-sessions`, `POST /platform/support-sessions/{id}/end` | `platform.support_access.start` | Support access (step 10b, A6): start needs `property_id` and `reason`; one open session at a time, 60 minutes, read-only, every request recorded |
| `GET /support-sessions`, `GET /support-sessions/{id}` | `staff.access_history.view` | The property's support sessions and the requests made during each |
| `POST /support-sessions/{id}/end` | `staff.account.manage` | The Manager ends a support session at their property (`reason` optional) |
| `GET /roles` | `settings.role.view` | Role presets and their permissions, read-only (step 10b) |
| `GET /roles/history` | `settings.role.view` | Every change to a role definition (G7): what, when, why (the approval), the release and how many memberships held the role |
| `GET /platform/role-history` | `platform.dashboard.view` | The same role-definition history for the Platform Owner (G7, R-D4) |
| `GET /platform/roles`, `GET /platform/roles/{id}` | `platform.dashboard.view` | The role catalog and one role's editor data (Phase 3b) |
| `POST /platform/roles`, `PATCH /platform/roles/{id}`, `POST /platform/roles/{id}/review`, `/archive`, `/restore` | `platform.role.manage` | Create (blank or copy), edit, decide a new catalog permission, archive, restore a custom role; reason required; built-ins refused; a stale `version` is 409 (Phase 3b) |
| `POST /platform/roles/{id}/preview` | `platform.role.manage` | The impact of a pending change; writes nothing (Phase 3b) |
| `GET /reservations/export` | `front_desk.reservation.export` | CSV of reservations by check-in date (step 10c); `from`, `to` (YYYY-MM-DD, at most 366 days); recorded (`data_exported`) |
| `GET /guests/{id}/history` | `guests.guest.view_history` | A guest's history (G3): registrations with where from, each change with before/after, renames and look-alike overrides with their reasons. Managers only (GU1) |
| `POST /guests/{id}/merge`, `POST /guests/{id}/merge-preview`, `POST /guests/duplicates` | `guests.guest.merge` | Elevated (reason). A merge marks the guest merged (`merged_into_id`) and moves no record (A7, contract M1). Manager and Property Owner (granted by `SeedGuestMergeGrants`, approved by Alleth, HAG-14 item 7) |
| `POST /guests/{id}/unmerge` | `guests.guest.unmerge` | Elevated (reason); restores what the merge filled when untouched since. Manager and Property Owner |
| `GET /guests/export` | `guests.guest.export` | CSV of guests by registration date (step 10c); no government ID numbers (X3) |
| `GET /invoices/export` | `finance.invoice.export` | CSV of invoice lines by invoice date (step 10c) |
| `GET /finance/collections/export` | `finance.collections.export` | CSV of Collected / Refunded / Net Collected per hotel day (step 10c), from `Collections` |

## Subscription stages (step 10b, A7)

A lapsed subscription narrows what a property's people hold, on top of their role (worked out
per request by `App\Model\Subscription`, enforced only as far as `APP_SUBSCRIPTION_ENFORCEMENT`
allows: `report` | `grace` | `read_only` | `suspend`, B5):

- **Grace (7 days):** everything, with a warning.
- **Read-only (30 days):** every `view` permission (`Permissions::isView()`) plus
  `Permissions::READ_ONLY_KEEPS`: settling invoices, recording refunds (invoice, POS and deposit), and
  account security (deactivate, reactivate, reset a password; creating an account is refused, B2).
  `Permissions::WIND_DOWN` (`front_desk.reservation.manage`, and for time keeping `staff.time.clock`
  and `staff.time.correct`) is withheld but still allowed for named actions through
  `authorizeWindDown()`: checking a guest out, posting the room charge of a stay that has started
  (B1), clocking out and ending a break, and a Manager closing a forgotten open entry (K7). A refusal caused by the subscription says so; one the role never
  allowed doesn't.
- **Suspended:** nothing; sign-in is refused (403, recorded as `sign_in_refused`).

The Platform Owner and support sessions are not affected.

## Rules that stay outside permissions

- **Who may manage whom** (Phase 3a, PH-D3: `App\Auth\StaffHierarchy`). You manage someone, and may
  give a new account their role, only if that role's permissions are a **strict subset** of your
  own role's: a Manager manages Front Desk Staff at their own property and never another Manager
  (the same permissions), whatever the roles are called. The Platform Owner manages every
  property's staff and alone changes roles (PH-D4). Your own account: rename, change your password,
  see your history; nobody deactivates themselves. Before Phase 3a a Manager could rename,
  deactivate or reactivate a fellow Manager through the API; that is now refused (403).
- **Record state.** A settled reservation is locked; a booking with a downpayment can't be edited.
  Nobody gets past these.
- **Separation of duties** (purchase orders since A3; future: expenses, timesheets) compares the actor
  with the record, so it's never a permission. Nobody approves a purchase order they created, edited or
  submitted (read from `purchase_order_events`), unless the Property Owner has switched
  `approval_required` off (P15).
- **Queries about roles** (staff counts in Operations, Managers on the Platform dashboard and
  Subscribers) are reports, and move to memberships in Phase 2.

## Split candidates (only when a real role needs them)

- `pos.sale.charge_to_room`: a POS Cashier who may sell but not post to a guest's invoice.
- `front_desk.reservation.manage` is **the most likely to split** (noted 2026-10-03). It covers
  booking, editing, check-in/out, cancelling and posting the room charge. A Reservation Agent
  (books only), a night auditor (check-out only) or an Accountant (posts charges only) would each
  need part of it.
- `settings.configuration.view` → per configuration table: if a role needs rooms but not rates.
