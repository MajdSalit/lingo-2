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
