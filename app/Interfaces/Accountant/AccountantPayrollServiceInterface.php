<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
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

    /** Flips this month's `draft` rows to `pending_approval`; returns how many moved. */
    public function submitForApproval(int $month, int $year): int;

    /** Negative employee-ledger entries — a deduction is money taken off. */
    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog;

    public function timesheet(int $teacherId, string $startDate, string $endDate): array;

    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance;

    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance;
}
