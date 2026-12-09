# Security findings

A permanent record of security issues found in StayVanta: what was wrong, how it was found, how it
was fixed, and whether it was ever exploited. Newest first. Add an entry for every finding, even
one fixed before release, so the pattern stays visible.

---

## SF-2026-009 · A stay date in an unusual spelling skipped the past-stay check

| | |
| --- | --- |
| **Status** | Fixed on main 2026-12-04 (`7346aba`, merged in #57); in production 2026-12-10 (`b63fd39`, #93) |
| **Severity** | Low: a signed-in person with booking rights could record or move a stay to a date already past without holding the past-stay permission or giving the reason it needs; the person was still recorded as the actor; no cross-property access, no financial figure changed by the entry itself |
| **Found** | 2026-12-04, in the review of the Rebook change (#54) |
| **Fixed** | Main 2026-12-04, `7346aba` (#57); production 2026-12-10, `b63fd39` (#93, deployed once its CI run was green) |
| **Exploited** | Not yet determined: a read-only audit query is being run against production; this entry is updated with its result |

**What was wrong.** The date rule on a reservation's `check_in` and `check_out` accepted spellings
other than `YYYY-MM-DD`, while the check that decides whether a stay starts in the past read only
that exact form. A date written another way was therefore saved but not recognised as past, so the
permission and reason that a past stay needs were not asked for. The entry was still an ordinary
booking or edit in `reservation_events`, with its actor.

**Fix.** `check_in` and `check_out` are accepted only as `YYYY-MM-DD` (a validator on
`ReservationsTable`); any other spelling is refused with 422 on add, edit and Rebook, and nothing is
saved. Documented in `backend/API.md`; covered by an API test. No schema change. The screens already
send dates in this form.

**Review of past use.** Pending. A read-only query lists reservations whose booking or edit was
recorded after their check-in date with no `backdated` or `corrected` event; each row is a lead to
check, not a finding. The result and the conclusion will be added here.

---

## SF-2026-008 · A failing request's query string reached the error log

| | |
| --- | --- |
| **Status** | Fixed, in production 2026-11-04 (`03a6b06`) |
| **Severity** | Low: personal data in a URL could reach Railway's log storage, but only when the request also failed with a 5xx or a PHP error; the screens send no personal data in URLs since SF-2026-003; not exposed to the public |
| **Found** | 2026-11-03, by the SF-2026-001–004 regression verification (Stage C, while writing the SF-2026-003 log guard) |
| **Fixed** | 2026-11-03, commit `3b4a790` (merged `77f7cbf`); deployed to production 2026-11-04 (`03a6b06`) |
| **Exploited** | No: production log review below |

**What was wrong.** SF-2026-003 took query strings out of the access log and `AppErrorLogger` logs
an expected 4xx refusal with its path only, but a real failure (any 5xx exception) and a PHP error
during a request went through CakePHP's own `ErrorLogger::getRequestContext()`. That appends
`Request URL:` with the full request target, query string included, and `Referer URL:` with the
whole referring page address, query string and fragment included. A request carrying a guest's
name, email or phone number in its URL that happened to fail would have written them to the
container's stderr and so to Railway's log storage, outside the retention routine.

No screen sends personal data in a URL (guest search and matching travel in a POST body since
SF-2026-003; the old `GET /guests?q=` is refused with a 400, which takes the 4xx path). It needed
an old client, a crafted request or a future endpoint, plus a failure. Stack traces were never
affected: CakePHP formats them without argument values.

**Fix.** `AppErrorLogger::getRequestContext()` logs the request's path and the referring page's
scheme, host and path only; the client IP line is unchanged. Tests:
`AppErrorLoggerTest::testAFailureLogsTheRequestAndRefererWithoutTheirQueryStrings`,
`testAPhpErrorLogsTheRequestAndRefererWithoutTheirQueryStrings`.

**Log review (production, read-only).** Railway keeps the API's logs from 2026-10-30 09:39 UTC
(2,221 lines up to 2026-11-03 12:33 UTC); nothing older is available. 0 responses with a 5xx status,
0 error-level lines, 0 `Request URL:`, `Referer URL:` or `Client IP:` lines and 0 trace frames: no
request context was logged at all in that window. Every query parameter the API reads is an id, a
date, a page, a status or an inventory or receipt-booklet search; none is a guest's detail.

**Conclusion:** no evidence of exposure. A failure before 2026-10-30 can't be checked, since Railway
keeps no older logs, but no screen has put personal data in a URL since SF-2026-003 went to
production on 2026-10-09.

---

## SF-2026-007 · A booking refusal could describe another hotel's room

| | |
| --- | --- |
| **Status** | Fixed, in production 2026-11-04 (`03a6b06`) |
| **Severity** | Low: information disclosure only (another hotel's room number, its service state and whether it was booked on given dates); no personal data, no cross-property change, no financial effect; needs a crafted API request by Manager or Front Desk Staff |
| **Found** | 2026-11-03, by the SF-2026-001–004 regression verification (Stage C, while writing the booking-room isolation test) |
| **Fixed** | 2026-11-03, commit `47c1538` (merged `1c6ea75`); deployed to production 2026-11-04 (`03a6b06`) |
| **Exploited** | No: production read-only audit and log review below |

**What was wrong.** Creating a reservation (`POST /api/reservations`) or moving one to another room
(`PATCH /api/reservations/{id}`) with another hotel's `room_id` was refused, as the
`roomInProperty` build rule requires, but the refusal said more than "not ours":
- `ReservationsController::assertRoomCanTake()` read the room by id alone, before the build rules,
  and refused with its number and state: "Room 204 is out of service…" for a booking, or
  "Room 204 is under maintenance…" for a walk-in. `AppErrorLogger` wrote that line, with the number, to
  the log.
- The `roomAvailable` build rule looked for clashing bookings by `room_id` alone. CakePHP runs every
  rule and the 422 response lists every error, so the answer also said "That room is already booked
  for those dates." exactly when that hotel's room was booked then. Repeating it with other dates
  would map another hotel's occupancy, room by room.
- `ReservationsTable::lockRoom()` took a `FOR UPDATE` lock on that hotel's room row for the length
  of the refused request.

Nothing was saved: the reservation was refused either way. The Front Desk screen only offers the
hotel's own rooms, so it took a crafted request with guessed ids.

**Fix.** `assertRoomCanTake()` and `lockRoom()` read and lock only the property's own room;
`roomAvailable` skips a room outside the property, so `roomInProperty` is the only answer. Another
hotel's room, in any state, is now refused exactly like a room id that doesn't exist. Tests:
`PropertyIsolationApiTest::testANewBookingSaysNothingAboutAnotherPropertysRoom`,
`testMovingABookingSaysNothingAboutAnotherPropertysRoom` (free, under maintenance, out of service,
booked on the requested dates, and nonexistent: identical refusals).

**Historical analysis (production, read-only).** Run on 2026-11-03 12:44 UTC inside a MySQL
`READ ONLY` transaction (MySQL 9.7.2), rolled back; printed ids and counts only.
- 2 properties (6 and 13 rooms, none deleted); active memberships 1 Manager + 2 Front Desk Staff and
  1 Manager + 1 Front Desk Staff.
- 0 reservations (deleted ones included) with another property's room, 0 with a missing room.
- 71 reservation events, 18 recording a room: 0 naming another property's room, before or after.
- 0 room service events ever, and every room is in service: no room has ever been under maintenance
  or out of service, so the first message could never have been produced in production.
- No booking holds a room today or later, so the availability answer had nothing to tell today.

**Log review (production, read-only).** Railway keeps the API's logs from 2026-10-30 09:39 UTC
(1,883 access lines up to 2026-11-03 12:33 UTC); nothing older is available. Reservation create
and edit: 6 × 201, 1 × 400 ("A past stay needs a reason…", unrelated), 1 × 422 of 87 bytes. 0 lines
with a room refusal ("Room … is"). The 422's size matches one rule error alone (own room booked, or
"not ours"), not the 150-byte pair that told another hotel's booking, and it sits between ordinary
bookings made from the screen.

**Conclusion:** no evidence of use. The room-state message was impossible in production; the
availability answer can't be ruled out before 2026-10-30, the oldest log Railway keeps, since a
refused request leaves no row.

---

## SF-2026-006 · Rates, categories and items could point at another hotel's rooms or categories

| | |
| --- | --- |
| **Status** | Fixed, in production 2026-11-04 (`03a6b06`) |
| **Severity** | Low-Medium (confirmed 2026-10-25 after the audit): mostly cross-property read (another hotel's room details and category names); one cross-property write (deleting a category changed, and recorded, another hotel's sub-category filed under it); every path needs a crafted API request by a Manager |
| **Found** | 2026-10-21, by the SF-2026-001–004 regression verification (stage B.1, the inventory of ids that arrive in request bodies), alongside SF-2026-005 |
| **Fixed** | 2026-11-03, commit `68a571f` (merged `03a6b06`); deployed to production 2026-11-04 (`03a6b06`) |
| **Exploited** | No: the production read-only audit (below) found no cross-property link, no category-delete trace and no change-log evidence (the change log starts on 2026-10-04) |

**What was wrong.** Four ids were saved from the request without checking that the row they name
belongs to the same property:
- a room rate's and a promo rate's `room_id` (`POST`/`PATCH /api/room-rates`, `/api/promo-rates`);
- an inventory category's `parent_id` (`POST /api/inventory-categories`);
- an inventory item's `inventory_category_id` (`POST`/`PATCH /api/inventory-items`).

With another hotel's id, the lists that load the linked row (`GET /api/room-rates`,
`/api/promo-rates`, `/api/inventory-categories`, `/api/inventory-items`, and the menu's stock
categories) showed that hotel's room (number, type) or category name. Prices were never affected:
`resolveBaseRate()` and `PromoRatesTable::multiplierFor()` already read only the property's own
rates. One path also wrote: `DELETE /api/inventory-categories/{id}` detached every sub-category by
`parent_id` alone, so if another hotel had filed a category under ours, our delete changed theirs and
recorded that change at their property under our Manager's name; their items in our category also
blocked our delete (and so revealed that they existed).

The item's `parent_id` was already checked. The Settings and Inventory screens only offer the
property's own rooms and categories, so it took a crafted request.

**Fix.**
- *Validation:* `AppController::ownReference()` refuses an id that isn't a row of the property (400
  "The selected room / parent category / category was not found."), before anything is saved, on
  create and edit.
- *Display:* the four `belongsTo` associations (`RoomRates`/`PromoRates` → `Rooms`,
  `InventoryItems` → `InventoryCategories`, `InventoryCategories` → `ParentCategories`) join only a
  row of the same property, so a link saved before the fix shows nothing of the other hotel's. (A
  rate left pointing at another hotel's room would read "All rooms" on Settings while pricing ignores
  it; the audit found none.)
- *Delete:* counts and detaches only the property's own items and sub-categories.

Tests: `PropertyIsolationApiTest::testARateCannotTargetAnotherPropertysRoom`,
`testInventoryCannotFileUnderAnotherPropertysCategory`,
`testOldLinksToAnotherPropertysRoomsOrCategoriesShowNothingOfTheirs`,
`testDeletingOurCategoryNeverTouchesAnotherPropertysCategories`.

**Historical analysis (production, read-only).** Run on 2026-10-25 02:42 UTC inside a MySQL
`READ ONLY` transaction (`transaction_read_only = 1`, enforced by the server; MySQL 9.7.2), rolled
back; printed ids and counts only.
- 2 properties, 19 rooms; 17 room rates (all room-specific), 5 promo rates (none room-specific);
  35 categories (none with a parent), 120 inventory items (all with a category); deleted rows
  included.
- 0 room rates and 0 promo rates on another property's room; 0 categories under another property's
  parent; 0 items in another property's category; 0 references to a missing row.
- 177 change-log rows for these four kinds since 2026-10-04 23:56 UTC: 0 values, before or after,
  naming another property's room or category.
- 0 changes to these rows by someone with no membership at the row's property (the delete-detach
  write would have left one).

**Conclusion:** never exercised. No cross-property link exists today and none appears in the change
log; no production category has a parent, so the delete path could not have fired. The change
log starts on 2026-10-04, so a link set and removed before then would leave no trace.

---

## SF-2026-005 · A menu item could be linked to another hotel's stock

| | |
| --- | --- |
| **Status** | Fixed, in production 2026-11-04 (`03a6b06`) |
| **Severity** | Medium: cross-property read (another hotel's stock item name, quantity and category) and cross-property write (each sale moved the other hotel's stock); needs a crafted API request by a Manager |
| **Found** | 2026-10-21, by the SF-2026-001–004 regression verification (stage B.1, the inventory of ids that arrive in request bodies) |
| **Fixed** | 2026-10-24, commit `2576d40` (merged `c5f4440`); deployed to production 2026-11-04 (`03a6b06`) |
| **Exploited** | No: the production read-only audit (below) found no cross-property link and no cross-property stock movement, ever |

**What was wrong.** `POST /api/food-menu-items` and `PATCH /api/food-menu-items/{id}` saved the
menu item's single stock link (`inventory_item_id`) from the request without checking that the
stock item belonged to the menu item's property. The recipe's ingredients and the options' stock
items were checked; this one field wasn't. With another hotel's item id:
- the menu response included that hotel's stock item (name, quantity, category);
- every sale of the menu item moved *that hotel's* stock (`FoodOrdersTable::place()` loaded the
  item by id alone, and `StockMovementsTable::record()` never compared the item's property with the
  request's), writing a `stock_movements` row and an Activity line at that hotel naming our staff;
- our orders were refused whenever that hotel's item ran short; cancelling returned stock to it.

The POS screen only offers the hotel's own stock, so it took a crafted request.

**Fix.**
- *Primary fix (menu item linked stock validation):* `FoodMenuItemsController::linkedStockItem()`
  refuses a link that isn't the property's own live stock (400 "The selected stock item was not
  found."), on create and edit. The menu response's stock link joins only the property's own item,
  so a link saved before the fix shows nothing.
- *Defence in depth (`StockMovementsTable::record()` property enforcement):* any movement of an item
  from a property other than the request's is refused, whatever led to it: sales, cancellations,
  recipes, options and manual movements.

Tests:
`PropertyIsolationApiTest::testAMenuItemCannotLinkAnotherPropertysStock`,
`testALinkToAnotherPropertysStockNeitherShowsNorMovesIt`.

**Historical analysis (production, read-only).** Run on 2026-10-21 13:14 UTC inside a MySQL
`READ ONLY` transaction (`transaction_read_only = 1`, enforced by the server; MySQL 9.7.2), rolled
back; printed ids and counts only.
- 2 properties; 96 menu items (88 with a stock link), 15 recipe rows, 5 options with stock,
  12 POS stock movements; 96 menu-item change-log rows since 2026-10-04 23:57 UTC.
- 0 menu items (deleted ones included) linked to another property's stock, and 0 linked to a missing
  item; 0 recipe rows and 0 options with another property's stock; 0 sale option snapshots with it.
- 0 POS stock movements at a property other than their order's; 0 stock movements at a property
  other than their item's; 0 POS movements by someone with no membership at that property.
- 0 menu-item change-log rows naming another property's stock, before or after.

**Conclusion:** never exercised. Stock movements are append-only and cover all history, so no sale
ever moved another hotel's stock. The change log starts on 2026-10-04, so a link set and removed
before then with no sale in between would leave no trace; nothing suggests one.

---

## SF-2026-004 · A Manager could switch off or rename a fellow Manager

| | |
| --- | --- |
| **Status** | Fixed in Permissions Phase 3a (`1ea4e25`); in production 2026-10-12 (`08c75e8`) |
| **Severity** | Low to medium: a Manager could deactivate (sign out and lock out), reactivate or rename another Manager at the same property, against the documented rule that Managers manage only Front Desk Staff |
| **Found** | 2026-10-12, while moving the staff hierarchy from role codes to permissions (Phase 3a) |
| **Fixed** | Phase 3a: `App\Auth\StaffHierarchy` decides who manages whom for every account action (create, edit, reset password, access history): only roles whose permissions are a strict subset of yours |
| **Exploited** | No: production and staging access events show no account change by a Manager to another Manager |

**What was wrong.** `UsersController::edit()` confined a Manager to their own property but checked
the role of the account being changed only for a role change. Renaming, deactivating and
reactivating a peer Manager were allowed, and the Staff screen offered Deactivate on every row but
your own. Only a peer's password reset was refused, by a separate role-code check. A Manager could
also read a peer Manager's access history.

**Fix.** Every action on someone else's account requires `StaffHierarchy::manages()` (403
otherwise); the staff list returns `manageable` and the screens offer only those actions. Tests:
`StaffHierarchyApiTest::testAManagerManagesFrontDeskStaffButNeverAPeer`.

---

## SF-2026-003 · Guest names, emails and phone numbers reached infrastructure logs

| | |
| --- | --- |
| **Status** | Fixed; in production 2026-10-09 (`51ffd14`). G8 removed the GET forms (`GET /guests?q=` refused, `GET /guests/match` gone) |
| **Severity** | Low to medium: personal data in Railway's log storage, readable by anyone with access to the Railway project; not exposed to the public |
| **Found** | 2026-10-09, while preparing the G5 retention proposal (reading the Apache log format and the guest API) |
| **Fixed** | G5, decision P6: guest search and matching send their values in a POST body; the access log records method, path and protocol only, never the query string |
| **Exploited** | No: the logs are only reachable through the Railway project |

**What was wrong.** The web server's access log line recorded each request's full URL. The booking
form's and Guests' duplicate check (`GET /guests/match?full_name=…&email=…&contact_number=…`) and
guest search (`GET /guests?q=…`) put guest names, email addresses and phone numbers in the URL, so
they were written to the container's stdout and kept by Railway's log storage, outside the app's
retention routine.

**Fix.** `POST /guests/match` and `POST /guests/search` take the values in the body (the GET forms
stay one release for compatibility; the screens no longer use them). The Apache `LogFormat` logs
`%m %U %H` instead of `%r`, so no query string reaches the log. Lines already written expire under
Railway's own log retention. Test: `RetentionApiTest::testGuestSearchAndMatchingTravelInTheBody`.

---

## SF-2026-002 · Reactivating an account revived its old session

| | |
| --- | --- |
| **Status** | Fixed (release 10a); in production 2026-10-06 (`9312559`) |
| **Severity** | Low: needs a deactivated account to be reactivated within 30 days, and a device that still holds its old token |
| **Found** | 2026-10-05, while preparing the build step 10 proposal (reading `UsersController::edit()`) |
| **Fixed** | Build step 10, part 1 (decision A8): deactivating revokes the token in the same transaction |
| **Exploited** | Unknown: sign-ins weren't recorded before step 10, so it can't be shown either way |

**What was wrong.** `PATCH /api/users/{id}` with `is_active: false` only flipped the flag. Every
request checks `is_active`, so the account was blocked at once, but its sign-in token (valid 30
days) stayed on the row. Reactivating the account within those 30 days made the old token valid
again: any device still holding it, such as a shared front-desk computer, was signed back in
without a password.

**Fix.** Deactivation now ends the session: the token and its expiry are cleared under a lock on the
user row, in the same transaction as the `account_deactivated` event, and a `session_ended` event
records it. A password set by someone else does the same (it already cleared the token). Test:
`AccessEventsApiTest::testDeactivatingNeedsAReasonEndsTheSessionAndReactivatingRevivesNothing`.

---

## SF-2026-001 · POS orders could reference another hotel's guest, room or reservation

| | |
| --- | --- |
| **Status** | Resolved |
| **Severity** | Medium: cross-tenant read of guest personal data (name, nationality, address, contact number, email) by guessing ids |
| **Found** | 2026-10-02, by the new `PropertyIsolationApiTest` on its first CI run (build step 2) |
| **Fixed** | 2026-10-02, commit `f44c396`; deployed to production 2026-10-02 (`055bf8d`) |
| **Exploited** | No (read-only production audit below) |

**What was wrong.** `POST /api/food-orders` passed `guest_id`, `room_id` and `reservation_id` from
the request straight into the order (`FoodOrdersTable::place()`), without checking that they
belonged to the ordering property. A Manager or Front Desk Staff at one hotel could place an order
naming another hotel's guest, room or reservation. The order was saved, and the response (which
includes the order's guest and room) returned the other hotel's records. The order also stayed in
the first hotel's order list with the other hotel's guest attached.

Charge-to-room orders were not affected: they already required the guest to be checked in at the
ordering property. The POS screen itself only ever offered the hotel's own guests and never sent a
room or reservation id, so a normal user could not trigger it by accident; it needed a crafted API
request.

**Fix.** `FoodOrdersTable::assertOwnReferences()` checks that every referenced guest, room and
reservation belongs to the ordering property; otherwise the order is refused with
`400 "No such guest at this property."` (or room / reservation). It sits in the one function every
order goes through, so no caller can skip it.

**Verification.**
- `PropertyIsolationApiTest::testAnOrderCannotReferenceAnotherPropertysGuestRoomOrStay` fails on
  the old code and passes on the new; it stays in CI as a regression test.
- Confirmed on the live staging API: the same request returns 400.

**Historical analysis (production, read-only).** Run on 2026-10-02 inside a MySQL
`READ ONLY` transaction (`transaction_read_only = 1`, enforced by the server); printed ids and
counts only, no guest details.
- 11 POS orders in total (21 June to 22 July 2026), across 2 properties.
- 0 orders referencing another property's guest, room or reservation; 0 referencing a missing
  record. No order has ever carried a `room_id` or `reservation_id`.
- 0 invoices attached to another property's guest.
- POS orders can't be deleted through the API, so a successful exploit would have left a row.

**Conclusion:** never exercised, no guest data exposed, no remediation needed.

**Lesson.** Any id that arrives in a request body and points at another record needs the same
property check as an id in the URL. `PropertyIsolationApiTest` now covers this for every write
endpoint that accepts such ids; new endpoints must be added to it (see `CLAUDE.md`, testing).
