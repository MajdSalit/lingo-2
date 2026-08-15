<?php

namespace App\Decorators\Accountant\AccountantPayrollService;

use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedAccountantPayrollService implements AccountantPayrollServiceInterface
{
    public function __construct(private AccountantPayrollServiceInterface $innerService) {}

    public function consolidated(int $month, int $year): array
    {
        return $this->innerService->consolidated($month, $year);
    }

    public function submitForApproval(int $month, int $year): int
    {
        $start = microtime(true);
        Log::info("[AccountantPayrollService] Submitting the {$month}/{$year} payroll sheet for approval");

        try {
            $moved = $this->innerService->submitForApproval($month, $year);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[AccountantPayrollService] Moved {$moved} draft payroll rows to pending_approval for {$month}/{$year} in {$ms}ms");

            return $moved;
        } catch (\Exception $e) {
            Log::error("[AccountantPayrollService] FAILED to submit the {$month}/{$year} payroll sheet. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->deductionsLog($filters, $perPage);
    }

    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $start = microtime(true);
        Log::info("[AccountantPayrollService] Employee {$employeeId} paying out teacher {$teacherId} for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->payout($teacherId, $branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[AccountantPayrollService] Paid out teacher {$teacherId} with voucher #{$result->id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[AccountantPayrollService] FAILED to pay out teacher {$teacherId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function timesheet(int $teacherId, string $startDate, string $endDate): array
    {
        return $this->innerService->timesheet($teacherId, $startDate, $endDate);
    }

    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance
    {
        $start = microtime(true);
        Log::info("[AccountantPayrollService] Employee {$employeeId} requesting a payroll advance for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->requestAdvance($branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[AccountantPayrollService] Recorded advance request #{$result->id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[AccountantPayrollService] FAILED to record a payroll advance for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance
    {
        $start = microtime(true);
        Log::info("[AccountantPayrollService] Employee {$employeeId} applying '{$action}' to advance #{$advanceId}");

        try {
            $result = $this->innerService->actionAdvance($advanceId, $employeeId, $action);
            $ms = round((microtime(true) - $start) * 1000, 2);
            $status = $result->status instanceof \BackedEnum ? $result->status->value : (string) $result->status;
            Log::info("[AccountantPayrollService] Advance #{$advanceId} is now {$status} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[AccountantPayrollService] FAILED to apply '{$action}' to advance #{$advanceId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
