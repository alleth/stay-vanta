# Backlog

Agreed follow-up work that isn't on the current build order. Each item says when it becomes
ready, so it isn't started too early.

## Priority order (approved 2026-12-02)

The order work is picked up, so nothing half-built is left and blockers come before what they
unlock. Every feature still goes through the design review in `CLAUDE.md` before code.

1. **Close open work** (done for StayVanta: B1 fix, landing wording and the Railway config move are
   merged; the dashboard check is done; promotion to production follows testing on staging).
2. **Reservation Types phases 2-5**, starting with the deposit foundation (in progress). Approved,
   designed, phase 1 accepted; advance bookings are what a property uses most.
3. **UI-016 action feedback**, stage A kit (in progress), then reproducing bugs B2 and B3. They may
   double-record POS sales and stock.
4. **Time keeping (Staff → Time):** design review first, no code (waiting for a decision).
5. **Rooms: housekeeping and maintenance** (next). Larger; needs screen design; check-out creates
   cleaning tasks.
6. **Starter roles and a Property Owner role** (next), which unlocks Void & Reissue and approvals.
7. **Back office, in map order:** Purchasing, stock counts, Expenses, Cash shifts (waiting; each
   needs a design review and separation of duties).
8. **Multi-property switcher / Portfolio** (UI-011; waiting until a customer needs it).
9. **Small items in parallel when a developer is free:** Front Desk reservations export button, the
   remaining UI items (003, 005, 007-014), phpcs cleanup, `existsIn` rules (next).
10. **Last, only on an explicit go:** Phase 3d-3 (irreversible), the `CLAUDE.md` cleanup, Privacy
    Policy publication (waiting for its remaining values).

Not scheduled: anything that conflicts with `CLAUDE.md`'s freeze or approval rules.

## Content review after the terminology settles

**Ready when:** the naming release (build step 3) is in production and its terms have been in use
for a while, so screenshots and wording only need redoing once.

**Why it's deferred:** step 3 changes the application only. Marketing and help content was left
unchanged on purpose (decided 2026-10-02) to keep that release focused and low-risk.

Review and update together, as one release:
- [x] Landing page (`frontend/src/pages/Landing.jsx`): approved terms and new headline, done ahead of the rest (PR from `agent/andy/landing-terms`); the items below stay open
- [ ] Terms of Service (`frontend/src/pages/TermsOfService.jsx`)
- [ ] Privacy Policy (`frontend/src/pages/PrivacyPolicy.jsx`)
- [ ] Help documentation
- [ ] Screenshots
- [ ] User guides and onboarding / training material

Use the terminology change log of the naming release as the source for every renamed term:
Operations, Finance, POS, Platform Owner / Manager / Front Desk Staff, Collected, Outstanding,
Receivables, Vacant, Not billed / Billed / Settled, Post room charge.

## Platform Owner access to hotel data: resolved in step 10b

**Resolved 2026-10-06 (step 10b, part 2):** the platform flag grants only the platform's
permissions (the 24 `PO†` grants are gone); a person without a membership or the flag is scoped
to nothing; hotel data is reached only through a support session (`SupportSessionsController`,
A6). Kept below for the record.

**Ready when:** Permissions Phase 2 (build step 10) introduces memberships and turns the Platform
Owner into a platform flag. Phase 1 keeps today's behavior unchanged on purpose.

**What:** the Platform Owner (`users.property_id` null) passes every hotel endpoint that has no
role check, plus every `owner, admin` check on hotel configuration. `scopeToProperty()` applies no
filter when no `property_id` is passed, so `GET /api/guests` returns every hotel's guests and
`POST /api/invoices/{id}/settle` reaches any hotel's invoice. The screens show the Platform Owner
only Dashboard and Subscribers. The `PO†` grants in `docs/PERMISSIONS.md` mark every case.

**Why it's here, not in SECURITY-FINDINGS:** the behavior is intentional (support access by the
platform operator), not an accident. It's an architectural concern, decided 2026-10-03, and
unrestricted access must not stay permanent.

Direction:
- [x] Platform access is separate from property permissions: the platform flag grants only
  `platform.*`.
- [x] "No property" never means "all properties". A null property id grants nothing outside
  explicit platform endpoints.
- [x] Support access to a hotel is deliberate: started explicitly, scoped to one property, time
  limited, and recorded with actor, reason and timestamp in `access_events`.

## CI gate on deployment: resolved (under observation)

**Status (2026-10-03): working on staging and production.** Railway's "Wait for CI" is enabled on
the `stay-vanta` service in both environments, and both now hold deployments back:
- **A failing run blocks the deploy.** `961e850` and `d7352c0` failed CI on `main` (a migration
  ordering bug, see CLAUDE.md "migrations must work on a fresh DB in order"): Railway marked both
  deployments `SKIPPED` and staging stayed on the previous good build. This is the proof by a
  failing run that the item asked for.
- **A passing run deploys after CI.** `390a888` sat in `WAITING` until its CI run passed, then
  built and deployed. Production has waited the same way since `30afd87`.
- Earlier the same day staging went live 54 s to 97 s before CI finished (five pushes, e.g.
  `776c9c2`); that stopped once the setting took effect on the staging service.

**Keep observing:** after each push, check that staging's deployment shows `WAITING` before CI
finishes. If a failing commit ever reaches staging again, reopen this item; the fallback plan is to
deploy from CI (Railway auto-deploy off, a final workflow job triggers the deployment with a
Railway token kept as a GitHub secret).

**Note:** a CI run that is cancelled or re-run (a GitHub hiccup) leaves Railway's deployment
`SKIPPED` even when the re-run is green; push an empty commit to redeploy.

## Step 7 agenda: refunds, credit notes, adjustments and what "Collected" means

**Ready when:** step 7 (the shared collections calculation) starts. Not before: finance semantics
don't change during step 6 (decided 2026-10-03).

**Why:** settled invoices are immutable from step 6, with **one documented exception**: the
downpayment refund on cancelling an advance booking adds a negative line to the downpayment's
settled invoice (recorded as `refund_recorded` in `invoice_events`). Its effect is that the refund
lowers Collected on the day the downpayment was collected, not the day the money went back.

**Decided 2026-10-03 (7b review, D1–D8):** Collected = cash in, Refunded = cash out, Net Collected
= the difference, each on the day the money moved; refunds are their own events (ending the
exception); pre-7c downpayment refunds restated once to their own day; cancelled paid POS sales
with no refund on record stay collected; refund method recorded; no backdating. Manager refunds
on settled invoices (`finance.invoice.refund`) approved as S1.
- [x] 7a: one shared calculation (`App\Model\Finance\Collections`), figures unchanged.
- [x] 7c-1: `method` columns, the cash-movement calculation beside today's, the restatement list
  logged on deploy (`bin/cake cash_restatement`). No figure changes.
- [x] 7c-2: the switch (refund events, UI, reports), `APP_COLLECTED_MODEL=cash|historical` for
  one release. In production 2026-10-04 (`385b5b0`); restatement at the switch: nothing moved.
- [x] Cleanup release (G8a, L-D4): `APP_COLLECTED_MODEL` removed; `Collections::historical()`
  kept only for the read-only `bin/cake cash_restatement` comparison (decided 2026-10-09). The
  pre-7c `downpayment_refund` line handling stays: that history stays.
- [ ] Settlement and downpayment collection record no payment method (refunds do): add
  `method` to `settled` / `settled_on_creation` so cash in can be reconciled by method too.
- [ ] A mistaken refund can't be corrected yet: needs a `refund_corrected` event referencing the
  original (append-only), Manager + reason.
- [ ] Deferred: credit notes (need a credit-memo booklet series) and voids (not built).

## Findings from the event foundation (step 5, decided 2026-10-03)

Carry these into steps 6–10:

- [ ] **Backfills report added and skipped counts**, per table and property, in the log line, not
  only the final check. (`BackfillActivityIndex` discards what `ActivityBackfill::run()` returns,
  so its additions had to be worked out from the check.)
- [ ] **An operational workflow for maintenance commands** on Railway. `bin/cake activity_backfill`,
  later invoice/reservation backfills and privacy redaction need a sanctioned way to run against
  staging and production (a one-off job, or `railway ssh` with an approved key), not a local run
  pointed at a Railway database.
- [ ] **Event feeds keep one business action together:** events that share a correlation id stay
  grouped and in recorded order (`ActivityIndexTable::forCorrelation()`).
- [ ] **`occurred_at` is the authoritative time** of an event. The step 5 feed still shows each
  record's `created` (same second today); the event feed shows `occurred_at`. For a backdated stay
  that's when it was recorded, not the stay's dates.
- The deployment gate (resolved, under observation) is described above ("CI gate on deployment").

## Move both Railway services off Config as Code

**Decided 2026-12-02:** dashboard settings (`DEPLOYMENT.md` §2, "Service settings").
`backend/railway.json` is removed (PR #15). The CareerPass part of this move is a separate
project and stays open.

**Cutoff:** this entry first recorded 2026-12-01. Railway's documentation read on 2026-12-02 says
existing `railway.json` / `railway.toml` files are read until **2027-01-01**
(https://docs.railway.com/infrastructure-as-code).

- [x] Dashboard set for `stay-vanta` and `retention`, in staging and production, config-file path empty
  (checked 2026-12-03: every setting matches `DEPLOYMENT.md` §2; `stay-vanta` Serverless is on in
  staging by choice, off in production).
- [x] `backend/railway.json` removed (PR #15).
- [ ] Merged; staging deployments checked (Dockerfile build, restart policy, retention schedule).
- [ ] Production: dashboard set, then promoted and checked the same way.
- [ ] First scheduled `retention` run after the change checked in each environment.

**Not chosen:** Infrastructure as Code (`.railway/railway.ts`, applied by CLI, not on push). Its
reference doesn't document restart policy, cron schedule, Serverless or Dockerfile settings (read
2026-12-02). Revisit if it does.

## Smaller items

- [x] **Step 8 follow-ups (in production 2026-10-04, `d9cda62`).** `reservations.receptionist_id`
  is no longer stamped or returned (G8b; L-D2: the column and its values stay). The catch-all routes that answered 401 for a non-existent API
  path were removed in G8a: an unknown path now answers 404.

- [x] **Staging database slept when idle (observed 2026-10-04; sleeping disabled 2026-10-18).**
  Railway stopped the staging MySQL container about 10 minutes after its last activity ("Received
  SHUTDOWN from user <via user signal>") and woke it on the next request, which took about 45 s;
  requests in that window got 500 "MySQL server has gone away". It cost one false alarm during the
  7c-1 check, and it is why the retention job's `db_wait` exists: the first staging deploy of the
  `retention` service (2026-10-18) failed its first connections and restarted while MySQL woke.
  **Now:** sleeping is disabled in staging, for the API (2026-10-18 07:36 UTC) and for MySQL (08:19
  UTC). `db_wait` stays: it also covers a database restart, slow readiness at start-up and a brief
  loss of connectivity (90 s budget, `DEPLOYMENT.md` §6). If sleeping is turned back on, the old
  advice holds for staging comparisons: wake MySQL and wait for "ready for connections" first.
  Production has shown no sleeping.

- [x] **Staff accounts can name a property that doesn't exist.** (Done: `POST /api/users` answers 400 "That property does not exist."; `PropertyMembershipsTable` has `existsIn` rules for person, property and role. The retired `users.property_id` needs none.) `POST /api/users` as the Platform
  Owner accepts any `property_id` (found 2026-10-03: a timed-out property creation left
  `property_id` 0 in a script, and two staging accounts were created bound to it; they're
  deactivated). `UsersTable` has no `existsIn` rule for `property_id`. Add one (Platform Owner
  only today, so no isolation risk: such a user sees nothing). Phase 2 memberships replace the
  column anyway.

- [ ] **Configuration rows can name a property that doesn't exist** (no foreign keys). Found
  2026-10-05 by the step 9 baseline on staging: `extra_charges` id 1 belongs to no existing
  property (likely the early check-in fee seeded for one of the accounts above). The first
  baseline release stopped at "An event subject must belong to a property" and **staging's boot
  failed its migrations for about 20 minutes** (502) until `f4aeade` made the baseline skip and log
  such rows. Before production: nothing to do (the baseline now skips them). Later: find such rows
  in every property-owned table and decide, row by row, whether to remove them (soft delete) or
  leave them; add `existsIn` rules. Lesson for every data migration: a failure blocks the boot, so
  a backfill must report an unexpected row, not throw on it.

- [ ] **Step 9 follow-ups (in production 2026-10-05, `b6ecca2`).**
  - Production's baseline took 61 s for 186 rows (about a third of a second per row through the
    public database proxy), and the API doesn't answer until migrations finish: the first request
    after the deploy waited 24 s. Before a larger backfill runs on boot, batch its inserts (one
    multi-row insert per table) or move it to a command run after the deploy; private networking
    (below) would also help.
  - Bookings made before the release have no fixed rate: they follow the live room rate until
    their room charge is posted, and their price view says so. Nothing to do; it ends as they're
    billed.
  - Not yet audited: inventory item details (name, unit, category, low-stock threshold, tracking
    type, soft delete), guest record edits, and room status changes. Each needs its own owner's
    ledger (Inventory; Guests; the future Rooms module).

- [ ] **A cancelled stay's invoice stays open at ₱0** and counts in the Outstanding *count*
  (the amount is right). Seen in step 9 QA: a walk-in's room charge posted, then the stay cancelled
  (reversed). Decide whether a fully reversed invoice should close or be left out of the count.

- [ ] **phpcs backlog:** about 97 pre-existing style violations in 43 files. Clean them up, then add
  `composer cs-check` to CI so style is enforced.
- [ ] **CI action versions:** GitHub warns that `actions/checkout`, `actions/cache` and
  `actions/setup-node` v4 run on a deprecated Node version; bump them. `ubuntu-latest` moves to
  Ubuntu 26 from 19 October 2026; watch the first run after that.
- [ ] **Private database networking:** the API reaches MySQL through Railway's public proxy
  (`MYSQL_PUBLIC_URL`). The private `MYSQL_URL` would avoid proxy egress; try it on staging first.
