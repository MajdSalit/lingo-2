<?php

namespace App\Decorators\Accountant\AccountantPayrollService;

use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use App\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedAccountantPayrollService implements AccountantPayrollServiceInterface
{
    public function __construct(private AccountantPayrollServiceInterface $innerService) {}

    public function consolidated(int $month, int $year): array
    {
        return $this->innerService->consolidated($month, $year);
    }

    public function submitForApproval(int $month, int $year, ?int $branchId = null, ?int $employeeId = null): int
    {
        $start = microtime(true);
        Log::info("[AccountantPayrollService] Submitting the {$month}/{$year} payroll sheet for approval");

        try {
            $moved = $this->innerService->submitForApproval($month, $year, $branchId, $employeeId);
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

    // ---- Phase 4: the approval ladder and the two per-record operations -----------------
    //
    // Logged in full, every one of them. These are the moves an argument about a month's
    // payroll is reconstructed from — who approved it, who refused it and why, what was
    // asked for against what arrived — and the refusals matter as much as the successes.

    public function approvePeriod(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod
    {
        return $this->trace(
            "Employee {$employeeId} approving the {$month}/{$year} payroll period for Branch ID: {$branchId}",
            "FAILED to approve the {$month}/{$year} payroll period for Branch ID: {$branchId}",
            fn () => $this->innerService->approvePeriod($month, $year, $branchId, $employeeId),
        );
    }

    public function rejectPeriod(int $month, int $year, int $branchId, int $employeeId, string $reason): PayrollPeriod
    {
        return $this->trace(
            "Employee {$employeeId} rejecting the {$month}/{$year} payroll period for Branch ID: {$branchId}",
            "FAILED to reject the {$month}/{$year} payroll period for Branch ID: {$branchId}",
            fn () => $this->innerService->rejectPeriod($month, $year, $branchId, $employeeId, $reason),
        );
    }

    public function requestFunds(int $month, int $year, int $branchId, int $employeeId, ?float $amount = null): PayrollPeriod
    {
        return $this->trace(
            "Employee {$employeeId} requesting payroll funds for {$month}/{$year} at Branch ID: {$branchId}",
            "FAILED to request payroll funds for {$month}/{$year} at Branch ID: {$branchId}",
            fn () => $this->innerService->requestFunds($month, $year, $branchId, $employeeId, $amount),
        );
    }

    public function recordFundsTransfer(int $month, int $year, int $branchId, int $employeeId, float $amount): PayrollPeriod
    {
        return $this->trace(
            "Employee {$employeeId} recording a payroll funds transfer of {$amount} for {$month}/{$year} at Branch ID: {$branchId}",
            "FAILED to record the payroll funds transfer for {$month}/{$year} at Branch ID: {$branchId}",
            fn () => $this->innerService->recordFundsTransfer($month, $year, $branchId, $employeeId, $amount),
        );
    }

    public function confirmFunds(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod
    {
        return $this->trace(
            "Employee {$employeeId} confirming payroll funds received for {$month}/{$year} at Branch ID: {$branchId}",
            "FAILED to confirm payroll funds for {$month}/{$year} at Branch ID: {$branchId}",
            fn () => $this->innerService->confirmFunds($month, $year, $branchId, $employeeId),
        );
    }

    public function updateRecord(string $recordId, array $data, int $branchId, int $employeeId): Model
    {
        return $this->trace(
            "Employee {$employeeId} editing payroll record {$recordId} at Branch ID: {$branchId}",
            "FAILED to edit payroll record {$recordId} at Branch ID: {$branchId}",
            fn () => $this->innerService->updateRecord($recordId, $data, $branchId, $employeeId),
        );
    }

    public function payRecord(string $recordId, array $data, int $branchId, int $employeeId): Model
    {
        return $this->trace(
            "Employee {$employeeId} paying payroll record {$recordId} at Branch ID: {$branchId}",
            "FAILED to pay payroll record {$recordId} at Branch ID: {$branchId}",
            fn () => $this->innerService->payRecord($recordId, $data, $branchId, $employeeId),
        );
    }

    /**
     * The open-try-close shape the methods above this block write out by hand, factored
     * for the seven that arrived together. Same three lines, same order, same duration —
     * writing it seven more times is seven more places for the catch to be forgotten.
     */
    private function trace(string $opening, string $failure, \Closure $operation): mixed
    {
        $start = microtime(true);
        Log::info('[AccountantPayrollService] '.$opening);

        try {
            $result = $operation();
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info('[AccountantPayrollService] Done: '.$opening." in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[AccountantPayrollService] '.$failure.'. Error: '.$e->getMessage());
            throw $e;
        }
    }
}
