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
