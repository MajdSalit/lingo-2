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
  mirrors compute the same formula — `outstandingFor()`, `StudentSessionService::assertReservationAllowed()`
  and the `statement()` header — and agree only because `paid_amount` can never exceed `amount`.
  **If you change the formula, change all four.**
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
