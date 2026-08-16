# Accountant API — open items and decisions

Companion to `2026-08-13-accountant-role-api-phase1-design.md`. Everything here is **known and
deliberate**. It is written down because a reviewer's notes are not where a maintainer looks.

## Decisions the repo owner made during the build

| Decision | Consequence |
|---|---|
| Student email is **required** | Contradicts the CDC, which collects no email on `POST /students`. The frontend must add the field or that call 422s. |
| Fines are **first-class records** (`student_fines`), not a bump to `total_price` | Payments allocate to fines first, then the fee, writing a voucher per part. |
| Fine collection pays a **5% commission** | Read from `commission_rules.fine.collected`, honouring `employee_commission_rule.override_value`; lands in `employee_ledgers` inside the payment transaction. |
| Session reservations are **blocked on arrears**, configurably | `institute_financial_policies` per branch: `block_unpaid_reservations` and `unpaid_session_allowance`. No policy row means allow. |
| A split tender is reported **additively** | `related_voucher_ids` on the payment response; the receipt carries a `tender` block totalling the real amount handed over. Existing fields kept their meaning. |
| Treasury **closure** keeps the day-only model | The real model is an admin-ordered cashbox handover that has not been designed. Revisit when it is. |

## Gaps that need a product decision

1. **A levied fine cannot be cancelled by any route.** Reversing the levy voucher refunds nothing
   (it carried no cash) and leaves the `StudentFine` standing. `StudentFine` uses `SoftDeletes`
   but no code path calls `delete()`. An accountant who fines a student by mistake has no undo.

2. **A certificate's `price` is never collected.** `updateCertificateStatus('paid')` stamps
   `paid_at` but writes no treasury row, so the status asserts money moved with nothing behind it.
   There is also no endpoint in this phase that *creates* a certificate request.

3. **Reversal does not unwind three counterparty records.** `reverse()` restores the drawer, and
   for student payments it also un-credits `student_course.paid` / `student_fines.paid_amount`.
   It does **not** unwind:
   - a fine **levy** — the fine survives (see 1)
   - a **payout** — `TeacherPayroll.status` stays `paid`, and `submitForApproval()` only picks up
     `draft`, so that row can never re-enter the approval ladder
   - an **advance** — it stays `approved`, and the once-only guard then refuses to re-action it,
     leaving it approved, unpaid and unactionable

   The behaviour is documented at the site (`TreasuryService`, the `KNOWN EXCEPTION` block).
   Whether a reversal *should* unwind these is unresolved.

4. **`timesheet()` can understate what a teacher is still owed.** `total_paid_syp_new` sums
   `teacher_payrolls.net_salary` for `paid` rows rather than the payout vouchers actually written,
   so a partial payout reports the full `net_salary` as paid, and a payout recorded with no
   payroll row never reduces the balance at all.

5. **`qr_code_data` encodes one leg of a split tender.** The receipt's `tender` block totals the
   full amount, but the QR carries the requested voucher's own figure. Nothing renders it today
   (dompdf is absent). **When the PDF task is built, print one receipt per _tender_, not per leg** —
   otherwise a student handed both legs appears to have paid twice.

6. **`Admin\PayrollApprovalController::approve()` calls a method that no longer exists** on the
   interface or the class. Dead today — the route is commented out — and now annotated. Anyone
   re-enabling `PATCH /payrolls/approve` must rewrite that controller first.

## Known-good but worth knowing

- **`StudentFinanceService::REMAINING_SQL` is the single definition of what a student owes.** It is
  reused verbatim by `dues()`, `statement()`, `outstandingFor()` and both report figures. Three PHP
  mirrors compute the same formula — `outstandingForEnrolment()`,
  `StudentSessionService::assertReservationAllowed()` and the `statement()` header — and agree only
  because `paid_amount` can never exceed `amount`. **If you change the formula, change all four.**

  *Renamed in Phase 2, and the name that moved is the confusing one:* the private per-enrolment
  helper this line used to call `outstandingFor()` is now `outstandingForEnrolment(StudentCourse)`,
  and `outstandingFor(int $studentId)` is a NEW public interface method in front of it — it sums
  REMAINING_SQL over every non-withdrawn enrolment, so it is one of the SQL reuses, not one of the
  three mirrors. The deliverable-claim arrears gate is its only caller today.
- **Canonical lock order is enrolment → fines → treasury.** Two deadlocks were introduced by
  inverting it and both were caught only by hand-probing MySQL — SQLite compiles `lockForUpdate()`
  away, so CI cannot see this class of bug.
- **Date ranges: never `whereBetween` a `date`-cast or `dateTime` column with plain string bounds.**
  It silently drops the window's closing day. This bit three times: teacher pay at month end, a
  payment taken at 23:30, and the branch-comparison closure count. Use `whereDate >= / <=`.
- **Every cached read is branch-keyed** except the institute-wide exchange rate and the
  deliberately cross-branch `branch_comparison`.

## Deferred test-coverage backlog

Mostly assertion-thinness from a vacuity pass on the treasury: three of four `dailyStats` figures
checked for key presence rather than value, `source_type`/`source_id` never asserted,
`LoggedTreasuryService` has no test file, no-branch 403 untested on the six treasury endpoints.
None indicates wrong code. Two worth doing first:

- **`transactions()`'s `search` filter has no test at all.** The code is correct — the `orWhere`
  chain is properly grouped so it cannot escape the branch scope — but ungrouping it is the classic
  mistake and nothing would catch it.
- **`StoreTreasuryClosureRequest`'s `Rule::exists` ignores soft-deletes**, so a soft-deleted drawer
  in your own branch still validates for closure. One `whereNull('deleted_at')`.

---

# Phase 2 — inventory and shipping

Companion to `2026-08-15-accountant-api-phase2-inventory-shipping-design.md`, on the same terms as
everything above: known, deliberate, and written down because a reviewer's notes are not where a
maintainer looks. The gap numbering continues Phase 1's rather than restarting, so "open item 8"
means one thing in this repo.

## Gaps that need a product decision

7. **The loan period is invented.** `InventoryService::DEFAULT_LOAN_DAYS = 30` gives a returnable
   item its `due_back_at` when the claim body sends no `dueBackAt`. Nothing in the schema, the
   config, the contract or the rest of the repo defines a loan period — thirty days is a
   placeholder, chosen because leaving `due_back_at` null on a returnable item would make every
   loan open-ended while still counting under `activeLoansCount`. **Needs an owner ruling**, and if
   the answer varies by item it belongs on `inventory_items`, not in a constant.

8. **Cancelling a dispatched shipment returns the stock but does not reverse the shipping fee.**
   Deliberate, per spec §2.5: the carrier was engaged and paid. The consequence is that a
   `cancelled` shipment keeps a `treasury_log_id` pointing at a live `shipping` expense, so a report
   that trusts status alone will read the fee as belonging to a shipment that never arrived. Undoing
   it is a treasury reversal (`POST /accountant/treasury/transactions/{id}/reverse`) that nothing
   performs automatically — and Phase 1's open item 3 applies to that reversal too.

9. **The Phase 2 refusal messages have not been checked against the contract.** Three Arabic strings
   are verbatim from the CDC — the 409 `لا يمكن تعديل الطلب بعد اعتماده`, the 400
   `لا يمكن التراجع إلى حالة شحن سابقة`, and the arrears 403 `الطالب محظور بسبب متأخرات مالية`. Every
   other refusal in these 13 endpoints follows the English house style of Phase 1 because no Phase 2
   Postman collection was available while they were written. `docs/postman/6-Accountant.postman_collection.json`
   now covers all 45 routes, but it is **generated from the implementation** — the route table plus
   the FormRequest rules — so it is a description of the code, not evidence about the contract. Check
   the wording against the Postman workspace (Project 2 → `1-Admin`'s accountant equivalent) before
   release.

   The generator *is* now in the repo, at `docs/postman/generate-accountant-collection.php` — Phase 1
   kept its own in a scratch directory, which made "generated, not transcribed" a claim backed by
   nothing regenerable. It reads the router and the FormRequest rules, carries Phase 1's requests
   through byte-identically because they hold verified example **responses** no generator can
   synthesise, and is idempotent. The 13 Phase 2 requests carry no example responses for that same
   reason: only a live run produces one.

## Known-good but worth knowing

- **`InventoryMovementService` is the only thing that may change stock**, and `applyMany()` owns the
  one total lock order in the subsystem: ascending `inventory_item_id`, then `branch_id`. **No caller
  may sort for itself** — a second ordering is a deadlock, which is how Phase 1 produced two. The
  wider order is `stock → shipment → treasury`; `ShipmentService::updateStatus()` moves stock, *then*
  locks the shipment and re-runs both guards, *then* books the treasury.
- **`apply()`'s "must be inside a transaction" guard is inert under test.** `RefreshDatabase` already
  holds one, so `DB::transactionLevel()` is 1 and a service method that forgot its own
  `DB::transaction()` still passes every test. A green suite proves nothing here; read the call site.
- **One cache counter, `inventory_version`, serves both services.** `CachedShipmentService`
  references `CachedInventoryService::VERSION_KEY` rather than repeating the string. The
  over-invalidation is deliberate (spec §5.1). `inventory_main_v{n}` carries no branch and that is
  correct: `mainStock()` takes no branch and resolves the warehouse from the flag, so every caller in
  the institute is asking the identical question.
- **`CachedStudentFinanceService::outstandingFor()` is the one read there that is deliberately not
  cached.** It is a gate deciding whether physical stock leaves the building, and a stale entry fails
  silently in the direction that hands over the goods.
- **A claim needs an active enrolment at the caller's branch**, which is the only thing scoping
  `POST /accountant/students/{id}/deliverables/claim` to your own students — `students` carries no
  `branch_id`. A student without one gets 422, not 403 and not 0.0 outstanding.
- **`student_deliverables` does not soft-delete**, and neither does `inventory_adjustments`. The
  ledger is append-only and the deliverable points at a ledger row; hiding either from a query is the
  stock/ledger divergence spec §2.3 forbids. An earlier draft of the plan said otherwise and the
  trait, without the column, killed every query on the model.
- **`inventory_stocks` is protected by `unique(inventory_item_id, branch_id)`**, which is the reason
  the main warehouse is a `branches` row carrying `is_main_warehouse` rather than a NULL `branch_id`:
  MySQL treats every NULL in a unique index as distinct, so the NULL design would have allowed
  unlimited duplicate stock rows for the one location where a duplicate does the most damage.
  `AccountantSchemaTest` asserts it by inserting the duplicate, not by reading the index.

---

# Phase 3 — courses, audit, staff feed, backups

Companion to `2026-08-15-accountant-api-phase3-courses-system-design.md`, on the same terms as
everything above. The gap numbering continues Phase 2's, which ended at 9. This phase closes the
Accountant API at **54 routes**; there are no more endpoints to write.

## Gaps that need a product decision

10. **`AuditAction::ADJUST_TRANSACTION` has no possible writer, and cannot get one as the API
    stands.** The operation it names — `PUT /accountant/treasury/transactions/{id}` — is **403 by
    policy** (Phase 1: the treasury is reverse-only) and is answered in the controller, so no
    service ever runs and there is nothing to audit. Emitting the action anyway would record an
    adjustment the API refused. It is left unemitted and the exemption is guarded:
    `AuditActionCoverageTest` re-reads `TreasuryController::update()` and fails if it stops being a
    refusal or starts calling a service. **Needs an owner ruling — delete the enum case, or
    implement the endpoint.** Either resolves it; leaving it is the only outcome that keeps a
    documented action that nothing can ever write.

11. **The contract's WebSocket channel is documented but not built.** The CDC marks it *"Visual
    only"*, and no broadcaster is configured: `.env` sets `BROADCAST_DRIVER=log`, `routes/channels.php`
    holds nothing but Laravel's stock `App.Models.User.{id}` channel, there is no `app/Events`
    directory and no event class, and nothing in these 54 routes pushes. The staff feed is
    therefore **poll-only**: a client learns about a `low_stock` or `unpaid_student` notification by
    calling `GET /accountant/notifications`. If the frontend really needs a live feed, that is a
    broadcasting task, not a change to these endpoints.

12. **There is no `POST /accountant/tasks`, deliberately, and the source of tasks is outside this
    API.** The contract has no create route and its example `senderRole` is `teacher`, so within the
    accountant's world a task is read and acknowledged only — which is why `staff_tasks` is the one
    workflow table the seeder fills. Nothing in the repo writes a row to it in production. **Whoever
    owns the sending role has to write that endpoint**, or the accountant's task list is empty
    outside the seeder.

13. **The backup is data-only, and it runs inside the request.** Two separate limitations of
    `SystemBackupService`:
    - The dump contains `INSERT` statements and **no schema, no indexes, no triggers and no views**,
      so it is **not restorable on its own**: restoring means `migrate:fresh` on a matching code
      revision and *then* importing. A dump kept after the migrations have moved on will not load.
      `migrations` is deliberately excluded (step one of the restore writes that table itself), and
      `main_treasury_logs` carries the `prevent_treasury_logs_deletion` trigger, which the dump does
      not recreate. The file header says all of this; nothing enforces it.
    - It runs **synchronously inside the HTTP request**. On a small institute it is a fraction of a
      second; on a large one it will outlive the PHP/RoadRunner request timeout, and the evidence of
      that is a `database_backups` row stuck at `pending` with no file. Queueing it is the fix, and
      it is the same later decision `created_by`'s nullability is already waiting for (null = "the
      scheduler", which does not exist yet).

14. **The contract PDF and the report export are still stubs**, for the same one reason:
    `barryvdh/laravel-dompdf` is not in `composer.json`. `CourseBatchService::contractPdf()` is
    shaped exactly like `FinancialReportService::export()` and carries the same `TO-DO` block — both
    answer a well-formed payload with a link that nothing generates. `contractPdf()` is
    deliberately **not cached**, because its `expires_at` is three hours out and a cached copy would
    hand out a link that expires earlier than it claims. Installing dompdf is what unblocks these,
    the master payroll ledger (`app/Http/Resources/views/PDFs/master_payroll_ledger.blade.php`), and
    Phase 1's open item 5 — which is where the rule about printing one receipt per *tender* lives,
    and it must be read before the receipt PDF is written.

15. **`SystemBackupService::tables()` is Laravel-10-only API.** It calls `Schema::getAllTables()`,
    which Laravel 11 **renamed to `getTables()` and changed the row shape of** — L10 returns a
    driver-specific object whose table name sits under a differently named property per driver, L11
    returns a normalised array. This is the single line an upgrade breaks, it breaks at runtime
    rather than at boot, and the failure mode is a backup that records itself as `failed` rather
    than a fatal error anybody will notice. Check it first on any framework upgrade.

16. **Nothing in these 54 routes checks a role — the whole API is gated on `auth:sanctum` and
    nothing else.** Confirmed against `route:list`: every accountant route carries
    `App\Http\Middleware\Authenticate:sanctum` and no other guard, so **any authenticated user
    with any role** can post a treasury voucher, pay an instructor, adjust stock or take a
    database backup. This is deliberate and consistent with the rest of the app (the Phase 1
    design lists "authorization beyond `auth:sanctum`" as out of scope, and the Admin design docs
    make the same call), and the contract's "Admin only" markings — the exchange-rate update and
    the branch comparison — are documented per endpoint and left unenforced. It is recorded here
    because it is now the largest single risk in the finished API: this is the money surface, and
    it is the only one of these gaps where doing nothing has a security cost rather than a
    reporting one. The pieces are already in the database (`roles`, `permissions`, `role_user`,
    `permission_role`, seeded by `AuthorizationSeeder`); what is missing is a middleware or policy
    layer and a decision about which endpoints need which role.

## Known-good but worth knowing

- **The pure-PHP dump is one technique covering two engines, and that is the whole reason for it.**
  CI runs SQLite and production runs MySQL; two shell-out paths would mean the path CI tests is not
  the path production runs, so the tested path would prove nothing about the shipped one. (An
  earlier draft of this project claimed `mysqldump` was absent from the container. **That was
  wrong** — `/usr/bin/mysqldump` and `/usr/bin/sqlite3` both exist; the original check piped `which`
  through `head` and docker-compose warning lines ate the output. Spec §2.6 is corrected. The
  decision stands on the reason above, not on that premise, and the docblock of
  `..._300007_create_database_backups_table.php`, which repeated it, has been corrected too.)
- **Escaping in the dump is driver-dependent and load-bearing.** MySQL treats `\` as an escape
  character; SQLite has **none at all**, so doubling a backslash there silently stores two.
  `SystemBackupService::quote()` branches on the driver, and binary or NUL-carrying values go out as
  `X'hex'`, which both engines read. Restorability is proved rather than asserted: a test dumps a
  row holding Arabic, `'`, `\`, `%`, `"` and a newline, hard-deletes it, replays the statement with
  `DB::unprepared()` — **not** `DB::statement()`, whose `?` handling would read a dumped question
  mark as a bind placeholder — and compares byte for byte, on both drivers.
- **A failed dump does not throw and writes no audit line.** `create()` always returns the row; the
  controller maps `status = failed` to a 500 inside the usual envelope. `create_backup` therefore
  only ever names a backup that exists.
- **Two cache counters are bumped from outside their Cached decorator, not one.** `audit_version` is
  bumped by `AuditLogger` and `staff_feed_version` by `StaffNotifier` — both are undecorated writers
  with no interface, and most of what invalidates the staff feed (`low_stock` from
  `InventoryMovementService`, `unpaid_student` from `InventoryService`) is written from services on
  a different pipeline. Spec §5's claim that `audit_version` is "the one place" is corrected.
- **A rollback test that only counts rows has no teeth.** A notification written inside the caller's
  transaction rolls back with it, so the count passes either way. What catches the bug is the
  **cache counter**, which is not transactional: assert `staff_feed_version` did not move. Verified
  by mutation.
- **`low_stock` fires on the CROSSING, not on the state** — `$before > $min && $after <= $min` — so
  a shelf that sits low does not re-notify on every movement. A `min_quantity` of 0 means "notify
  when it empties", which is the literal reading and is pinned by a test.
- **A batch's `start_date` is its first generated session, not the date the caller sent.** Ask for a
  Friday start on a SUN/TUE schedule and the row reads Sunday. Holidays — the branch's own *and* the
  institute-wide `NULL`-branch ones — are skipped, and a schedule that cannot be placed is refused
  with 422 rather than truncated.
- **`courses` has no `code` column**, so "resolve the course by id or code" is implemented as **id
  or `course_name`**, branch-scoped. `CourseBatch::DAY_NUMBERS` is the single `SUN` → Carbon
  `dayOfWeek` map — not `App\Enums\DayOfWeek`, which holds `'Monday'`-style names and would reject
  every legal payload.
- **Occupancy is branch-scoped** (owner ruling): spec §2.2 called `averageOccupancyRate`
  institute-wide while §4.1 scopes `GET /courses` to the caller's branch. §4.1 won — §5's cache key
  carries the branch, which would be pointless for a figure identical everywhere. "Enrolled" means
  `withdrawn_at IS NULL`, and courses with a null or zero capacity are excluded from the average
  rather than counted as 0%.
- **`AuditLogger::record()` returns `?AuditLog`** — null when the write was swallowed — and it
  catches **`\Throwable`, not `\Exception`**: an action outside the enum raises `ValueError`, which
  is an `Error`, so a `catch (\Exception)` would let the single most likely failure escape into the
  money operation the log was describing. Nothing that can throw or query may be passed in a
  `metadata` argument either: arguments are evaluated *before* `record()` is entered, so its guard
  does not cover them.
- **`AuditActionCoverageTest` is what keeps the trail honest.** It maps every `AuditAction` case to
  the file that must emit it, greps for `AuditAction::CASE_NAME` there (call sites name the enum
  case, never a raw string — a mistyped string is swallowed by `record()`'s own guard and the line
  is lost in silence), and forbids emitting an action from any other file. Its `NOT_WRITTEN_YET`
  list is now empty.
- **`docs/postman/6-Accountant.postman_collection.json` still describes the code, not the
  contract.** Phase 2's open item 9 applies unchanged to the nine Phase 3 requests: they are
  generated from the route table and the FormRequest rules, they carry no example responses, and
  their wording has not been checked against the Postman workspace.
- **Do not regenerate the collection by redirecting straight into it.** `docker compose exec -T
  laravel.test php docs/postman/generate-accountant-collection.php > docs/postman/6-Accountant.postman_collection.json`
  truncates the file **on the host before the container opens it**, and the generator's first act is
  to read it — the run dies on `json_decode('')` and the collection is gone (git has it back). The
  generator's docblock now documents the two-step form: dump to `/tmp` inside the container, then
  `cat` it out.

---

# Phase 4 — the v4 gap-analysis contracts

Companion to `2026-08-16-accountant-api-phase4-gap-analysis-design.md`, on the same terms as
everything above. The gap numbering continues Phase 3's, which ended at 16. This phase takes the
Accountant API from 54 to **80 routes** — 27 endpoints, of which 26 are new routes and one
(`GET /accountant/tasks?direction=sent`) is a query parameter on a route Phase 3 already shipped.

Phase 3's open items **12** (there is no `POST /accountant/tasks`) and the notifications-have-no-
read-path note are **closed** by this phase; they are left standing above because they record what
was true for three phases and why.

**Dedicated unit tests were skipped this phase by owner instruction.** Route coverage, schema
assertions and the full suite on both drivers ran after every task, so regressions are caught;
what is not caught is a *new* endpoint being wrong in a way that touches nothing old. The list is
in "What skipping unit tests leaves unproven" below, and it is the shortest way back to confidence
if any of the decisions here is revisited.

## Gaps that need a product decision

17. **The endpoints the contract assigns to a MANAGER are not role-gated, and nothing else in the
    API is either.** This is the headline, and it is materially worse than Phase 3's open item 16.
    That item recorded that no route checks a role; this phase shipped five routes whose contract
    descriptions **name a different actor** —
    `PUT /accountant/payroll/consolidated/{period}/approve`, `.../reject`,
    `.../request-funds`, `.../funds-transfer` and `.../funds-transfer/confirm`. The approval ladder
    exists precisely so that the person who prepares payroll is not the person who approves it and
    releases the money, and with `auth:sanctum` as the only guard **the accountant who submits a
    month can approve it, request the funds, record their arrival and then pay every payslip in
    it** — the whole separation of duties the state machine models, defeated by the one thing the
    state machine cannot enforce. `POST /accountant/payroll/records/{id}/pay` is the endpoint that
    moves the cash, and its 409 gate checks the period's state, never who is asking.

    Nothing in the code hides this: the routes carry only `Authenticate:sanctum`, and
    `AccountantRouteCoverageTest`'s `PHASE_4_ROUTES` docblock says so. The database already holds
    `roles`, `permissions`, `role_user` and `permission_role` (seeded by `AuthorizationSeeder`);
    what is missing is a middleware or policy layer and a ruling on which endpoints need which
    role. **Until that exists, this is the largest single risk in the finished API.**

18. **`hourlyRateSYPNew` and `hoursWorked` are refused with 422, not stored — needs an owner
    ruling.** `PUT /accountant/payroll/records/{id}` accepts them through validation and
    `AccountantPayrollService::refuseHourlyPay()` then rejects them, naming `baseSalarySYPNew` as
    what to send instead. Neither payroll table has an hourly-rate or an hours column: this project
    pays teachers **per session** (`teacher_session_prices`), which is why Phase 1 already recorded
    `hourly_rate_syp_new` on the timesheet as stubbed. Adding the columns was considered and
    rejected — it would introduce a second, unbacked pay model that nothing computes, nothing seeds
    and no other endpoint reads, and would put `gross_salary` under two authors.

    Refusing rather than silently dropping is deliberate: a silent drop is the `sypOld` mistake in
    a different costume, and next month nobody could say what rate a figure was worked out from.
    **The ruling needed is which of three things is true**: the frontend should stop sending the
    fields; the institute really does employ hourly teachers and the schema needs an hourly pay
    model; or the frontend should compute the total itself and send it as `baseSalarySYPNew`.

19. **The dashboard prints `"$128,500"` on a figure that is in SYP-new.** `main_treasury_logs.amount`
    is the new pound; the v4 mock prints a dollar sign in front of it, and `DashboardService`
    reproduces the mock's pre-formatted string because the contract's example is authoritative and
    the View already reads that key. The real number travels beside it under `*_syp_new`, so a
    client that formats its own is correct. **This still needs an owner ruling**: either the mock's
    `$` is a placeholder the frontend will drop, or somebody expects those figures in dollars and
    the whole card is wrong by a factor of the exchange rate. It is one string in one resource to
    change once the answer is known.

20. **Both dashboard read shapes were inferred from View props, not contracted.** Spec §2.9 records
    it and the v4 contract's own description carries the ⚠️: there is no response example for
    `GET /accountant/dashboard/overview` or `.../activities`. Every number in them is read from the
    database and nothing is stubbed — but `receivables`, `treasury` and `pending` are **this
    implementation's additions** to what the mock showed, the key names are inferred, and the card
    is called `monthlyRevenue` no matter what `?timeframe=` says because renaming a key the View
    reads would break the page. Check both payloads against `AccDashboardContainer.jsx` before the
    frontend is wired to them; they may be entirely wrong in shape while being entirely right in
    arithmetic.

21. **Registration-receipt collection is USD-only, and `collected` can sit beside an unpaid
    enrolment.** Three consequences of spec §2.5's strict-match rule, all deliberate:
    - There is **no SYP-new leg**. Collection must equal `required_now_usd` exactly, and exact
      equality across a moving exchange rate is not equality — a receipt paid in new pounds could
      be short or over by the day's rate. A branch that collects registration money in SYP-new has
      no route for it and must use `POST /accountant/financials/students/{id}/payments`.
    - A receipt reads `collected` once its **instalment** is taken, even when
      `paid_amount_usd < total_amount_usd`. The status describes the instalment, not the debt;
      the debt lives on `student_course` and is what `GET /accountant/financials/students` reports.
    - `collect()` **409s rather than paying** when the receipt is not against the student's current
      enrolment. `recordPayment()` credits the student's latest live enrolment, so a student who
      withdrew and re-enrolled would otherwise have the receipt's money land on the wrong course;
      the guard compares the resulting voucher's `source_id` against the receipt's
      `student_course_id` and rolls the whole payment back. The old receipt is then uncollectable
      by any route, which is the honest failure but still a dead end for the accountant.

22. **Four writes are ungated in ways that go beyond "no role checks".** Phase 3's item 16 is about
    *who* may call; these are about *what a caller may reach*:
    - `POST /accountant/inventory/main/items` carries **no branch segment at all** — the warehouse
      is resolved from `branches.is_main_warehouse` — so any authenticated accountant can stock the
      institute's central warehouse.
    - `POST /accountant/notifications` announces to a whole branch, and `POST /accountant/tasks`
      raises a task **in the sender's own name against anyone** in it.
    - `POST /accountant/shipments/receipts/confirm` is **deliberately not branch-gated** (spec
      §2.10): it records the confirming branch's assertion that a waybill arrived, and the row
      carries `branch_id` so the assertion is attributable — but nothing stops a branch confirming
      receipt of a tracking number naming somebody else's leg. Nothing is mutated on the shipment,
      so the damage is a false record rather than moved stock.

23. **Approving a period does not touch the per-person payroll rows.** Spec §2.6 says the payslip
    `status` columns are untouched, so `GET /accountant/payroll/consolidated` can report
    `pending_approval` for a month whose `payroll_periods` row reads `payroll_approved`. Two tables
    describe overlapping facts and only one of them moves. This is a pre-existing divergence the
    phase left alone rather than a bug it introduced — but a reader of the consolidated sheet
    cannot see the period's state, and a reader of the period cannot see whose payslip is settled.

24. **Two operations write no audit line, because `AuditAction` has no case for them.** Spec §4.3
    declares nine new actions and neither of these is one:
    - **Editing a payslip** (`PUT /accountant/payroll/records/{id}`) changes somebody's pay and
      leaves nothing in `audit_logs`. The row's `updated_at` moves and that is all.
    - **Dismissing a dashboard activity** leaves only the `dashboard_activity_dismissals` row,
      which does carry who and when — so this one is recorded, just not in the audit trail.

    Adding a case for either is a one-line enum change plus the emit, but `AuditActionCoverageTest`
    enforces one owner per action, so it is a deliberate decision rather than a drive-by.

25. **A salary payment is all-or-nothing and SYP-new only.** `payRecord()` takes **no amount from
    the body**: the payslip's own net is what is disbursed, booked entirely in SYP-new through
    `TreasuryService::record()`. There is no partial payment, no USD leg and no way to pay somebody
    two thirds of a month. Whether that matches how the institute actually pays is unverified.

26. **`verifyClosure()` compares the drawer's all-time USD position, not the day's.**
    `POST /accountant/treasury/closures/verify` sums every USD income leg minus every USD expense
    leg for the branch, with **no date window and no subtraction of what previous closures already
    counted**, and compares that to the cashier's count. It writes nothing, so nothing is corrupted
    — but the figure it hands back is only meaningful in a drawer that has never been emptied.
    Separately, `main_treasuries.balance` is a SYP-new equivalent maintained by `record()`, so the
    two figures answer different questions and will visibly disagree once the rate moves. Phase 1's
    "closure keeps the day-only model" decision (top of this document) is the same unfinished
    thought; both want the same design, which is a cashbox-handover model nobody has drawn.

27. **A receipt confirmation never reconciles with the shipment it names, and nothing reads
    confirmations back.** By design (§2.10) confirming does not flip the shipment to `delivered` —
    that stays the sender's explicit ladder transition, so the two records can be compared instead
    of one silently overwriting the other. The gap is that **no endpoint compares them**: there is
    no list of confirmations, no "confirmed but never delivered" report, and `tracking_no` is
    indexed rather than unique so a waybill legitimately carries several. The data is being
    collected for a reconciliation screen that does not exist.

28. **There is no un-dismiss route.** `DELETE /accountant/dashboard/activities/{id}` writes a
    dismissal; reversing it means deleting the row by hand. Dismissals are per-employee and the
    audit line itself is never touched (verified over HTTP against MySQL during Task 6: the
    `audit_logs` row survived with its `entity_id` intact, `GET /accountant/system/audit-logs` still
    served it to the dismisser, and a second employee at the same branch still saw the card), so
    the cost of a mis-click is one card missing from one person's feed for good.

29. **`growth` on the dashboard is a convention in two places, not a measurement.** From a zero
    baseline it reports `+100.0%` (and `0.0%` when both periods are zero), and it compares this
    period *so far* against the **same elapsed slice** of the previous one — so a full previous
    month against three days of this one would otherwise report a collapse on the 3rd of every
    month. `comparison_period` travels in the payload so a reader can tell which case they are in.
    Both choices are defensible and neither is contracted.

30. **No v4 request-body contract is in the repo, so every body key in this phase is inferred.**
    The contract supplies **Arabic error strings** (those are verbatim) and response mocks; it does
    not supply request schemas. Body keys follow the schema plus Phase 2's camelCase idiom —
    `amountUSD`, `amountSypNew`, `recipientName`, `targetRole`, `entityName`, `entityId` — kept
    consistent across all six tasks so a later rename is mechanical rather than archaeological.
    Responses stay snake_case, as in every earlier phase. `StaffNotificationType::ANNOUNCEMENT` was
    added so a composed notification has a type to carry; the model **casts** `type` to that enum,
    so a client-supplied value outside it would insert cleanly and then raise a `ValueError` the
    next time the feed is *read* — a 500 on a page nobody would connect to the write. The
    FormRequest's `Rule::in` is what stops that, and it must stay.

## What skipping unit tests leaves unproven

Spec §8 listed five behaviours before the code existed. Updated for what the tasks actually built,
these are the first tests to write when the owner wants them — each names the one commit-sized
mistake that would ship silently today:

- **The strict-match rule on receipt collection** (§2.5). `collect()` compares
  `number_format(..., 2)` **strings**, not floats, so a float-comparison regression would look
  identical in review and accept a payment a cent short. Nothing proves a wrong amount is refused.
- **The payroll pay gate** (§2.6): that `POST /payroll/records/{id}/pay` answers 409 unless the
  period reads `funds_received`. This is the rule `payroll_periods` exists for, and it is enforced
  by one comparison inside one method.
- **The `sypOld` refusal** (§2.2), now centralised in `RefusesCancelledCurrency` and used by four
  services. One trait, no test — and the failure mode is a cashier's drawer short by whatever they
  were handed, with the receipt agreeing nothing was taken.
- **Cross-counter cache bumps** (§5). A missed `Cache::increment` is *silent*: the endpoint works,
  the data is an hour stale, and no assertion anywhere notices. `InventoryCacheTest`'s reflection
  provider covers the Inventory and Shipment interfaces only — `DashboardServiceInterface`,
  `RegistrationReceiptServiceInterface` and the payroll ladder have no equivalent.
- **Dispense atomicity**: that a failed treasury write rolls the stock movement back. Ground rule 9
  makes this untestable by accident anyway — `RefreshDatabase` already holds a transaction, so a
  service that forgot its own `DB::transaction()` still passes — so the test has to force the
  failure, not merely exercise the path.
- **Two more the phase added on top of §8's five**: the `EMP-`/`TCH-` prefix mapping in
  `updateRecord()`, which writes a *different column set per prefix* (`net_pay` vs `net_salary` —
  writing the wrong one silently does nothing), and `RegistrationReceiptService::collect()`'s
  re-enrolment guard, which is the only thing stopping a receipt's money landing on another course.

## Known-good but worth knowing

- **The plan's route arithmetic was wrong by one and the corrected number is 80, not 81.** Spec §4's
  endpoint 22 is `GET /accountant/tasks?direction=sent` — a query parameter on the `GET /tasks`
  Phase 3 shipped, not a route of its own. Every downstream target in the plan was one too high.
  Inventing a seventh URL for Task 5 to make the total match would have shipped a path no contract
  asks for. The ERD's **81 counts tables** and is a different number that happens to collide.
- **`tasks()`'s `direction=sent` filters by sender with NO branch predicate** — the sender is the
  scope, so an employee who moved branches keeps what they raised — and the cache key switches
  scope with it (`sent_{employeeId}` vs `incoming_{branchId}`). Two colleagues at one branch asking
  for their own sent items are asking different questions; sharing a key would answer one with the
  other's list. The dashboard's activity key carries the employee id for the identical reason: one
  person's dismissal would otherwise censor their colleague's feed for an hour.
- **`resolveAssignee()` matches a typed recipient name in PHP, over the branch's employees, and a
  name matching two people resolves to NEITHER.** `users` has no `name` column, and no portable SQL
  expression concatenates three nullable columns identically on MySQL and SQLite. Guessing would
  assign somebody else's work to them; the free text is stored either way, so nothing is lost.
- **Arabic relative time is rendered per instance, never by setting the app locale.**
  `$this->created_at?->copy()->locale('ar')->diffForHumans()` gives the mock's `منذ 10 دقائق`
  exactly. Under Octane an `App::setLocale('ar')` would outlive the request and change some other
  role's responses; verified in the container that a default-locale Carbon in the same process
  still answered `10 minutes ago`. `created_at` travels beside `time` for clients that format
  their own.
- **The canonical lock orders now read: enrolment → fines → treasury** for student money,
  **stock → shipment → treasury** for goods, and **period → payslip → treasury** for payroll. All
  three end at the treasury. SQLite compiles `lockForUpdate()` away, so CI can never see a
  deadlock introduced by inverting one.
- **`RegistrationReceiptService` injects the CONCRETE `StudentFinanceService`, not the interface**,
  because `CachedStudentFinanceService::bump()` is immediate rather than deferred and would misfire
  inside another service's transaction. Anything that calls a StudentFinance method from inside its
  own transaction has to do the same, or switch that bump to `DB::afterCommit` first.
- **Two hand-written anonymous doubles live in the unit tests** — of `TreasuryServiceInterface` in
  `StudentFinanceServiceTest` and of `FinancialReportServiceInterface` in
  `FinancialReportServiceTest`. Extending either interface is a **fatal error**, not a failing test,
  until the double grows the method.
- **`AuditActionCoverageTest::NOT_EMITTED_YET` is empty and must stay that way.** Task 1 declared
  all nine new actions ahead of their code and listed them there against the task that owed each
  one, with a test asserting every entry is *genuinely still unemitted* — so writing the audit call
  turned the suite red and named the line to delete. It worked four times in a row. `NOT_WRITTEN_YET`
  is empty too; `UNEMITTABLE` still holds `adjust_transaction` alone (open item 10).
- **The Postman collection is regenerated, not hand-edited, and Phase 4 had to fix the generator to
  keep that true.** `docs/postman/generate-accountant-collection.php` grouped new requests by URI
  prefix but *skipped* any folder already present in the file — fine while every phase added whole
  new folders, and wrong the moment a phase added routes under existing prefixes, which sent all 26
  of Phase 4's requests to an "Ungrouped" bucket. It now appends to an existing folder instead, and
  is still idempotent: a second run over its own output is byte-identical. It also learned the
  samples that keep the collection *runnable* — `sypOld: 0` rather than the `numeric` fallback of 1
  (five requests that would otherwise be guaranteed 422s), `Aug-2026` for `{period}`, `EMP-12` for a
  payslip id, and the omission of body keys the services refuse (`hourlyRateSYPNew`, `hoursWorked`)
  or overwrite from the URL (`branchId`).

  Phase 2's open item **9 still applies unchanged**: the collection is generated **from the
  implementation** — the route table plus the FormRequest rules — so it is a description of the code
  and not evidence about the contract, and the 26 Phase 4 requests carry no example responses
  because only a live run produces one.
