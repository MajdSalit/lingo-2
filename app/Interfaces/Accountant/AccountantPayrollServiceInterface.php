<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use App\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The whole payroll surface is declared here up front. Task 8 implements the first
 * three; payout(), timesheet(), requestAdvance() and actionAdvance() are declared now
 * so no later task has to rewrite this file, and their implementations throw until
 * Task 9 fills them in — a stub returning an empty result would read as working code.
 */
interface AccountantPayrollServiceInterface
{
    /** The month's staff and teacher rows plus the least-advanced row's status. */
    public function consolidated(int $month, int $year): array;

    /**
     * Flips this month's `draft` rows to `pending_approval`; returns how many moved.
     *
     * The branch and the submitting employee are OPTIONAL and arrived with Phase 4: given
     * them, this also opens the `payroll_periods` row that the approval ladder of spec
     * §2.6 runs on, and stamps who submitted it. Without them the per-person rows still
     * move — every pre-Phase-4 caller passes two arguments — but the period is not opened,
     * and the ladder has nothing to approve.
     */
    public function submitForApproval(int $month, int $year, ?int $branchId = null, ?int $employeeId = null): int;

    /** Negative employee-ledger entries — a deduction is money taken off. */
    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog;

    public function timesheet(int $teacherId, string $startDate, string $endDate): array;

    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance;

    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance;

    // ---- The payroll period's approval ladder (spec §2.6, endpoints 12-16) -------------
    //
    // One row per (branch, month, year). These five move it along; every one of them
    // answers 409 when the move is not the next rung, and every one is a fact about the
    // MONTH, never about anybody's payslip.

    /** `pending_approval` -> `payroll_approved`. */
    public function approvePeriod(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod;

    /** `pending_approval` -> `rejected`, carrying the reason it was refused. */
    public function rejectPeriod(int $month, int $year, int $branchId, int $employeeId, string $reason): PayrollPeriod;

    /**
     * `payroll_approved` -> `funds_requested`. A null amount asks for the sheet's own
     * total, which is the figure the branch would otherwise retype.
     */
    public function requestFunds(int $month, int $year, int $branchId, int $employeeId, ?float $amount = null): PayrollPeriod;

    /** `funds_requested` -> `funds_sent_notification`, recording what was actually sent. */
    public function recordFundsTransfer(int $month, int $year, int $branchId, int $employeeId, float $amount): PayrollPeriod;

    /** `funds_sent_notification` -> `funds_received`. The rung that unlocks payRecord(). */
    public function confirmFunds(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod;

    /**
     * Edit one payslip, addressed by the composite id of spec §2.7 — `EMP-{id}` for a
     * staff row, `TCH-{id}` for a teacher's. Refused once the period is approved.
     */
    public function updateRecord(string $recordId, array $data, int $branchId, int $employeeId): Model;

    /**
     * Disburse one payslip. **409 unless the period reads `funds_received`** — the rule
     * the whole payroll_periods table exists to enforce.
     */
    public function payRecord(string $recordId, array $data, int $branchId, int $employeeId): Model;
}
