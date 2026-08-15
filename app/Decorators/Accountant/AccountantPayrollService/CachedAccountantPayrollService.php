<?php

namespace App\Decorators\Accountant\AccountantPayrollService;

use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CachedAccountantPayrollService implements AccountantPayrollServiceInterface
{
    public function __construct(private AccountantPayrollServiceInterface $innerService) {}

    private function bump(): void
    {
        // Deferred to the OUTERMOST commit: submitForApproval() and Task 9's money
        // writes run inside their own transaction, and bumping mid-transaction would
        // publish a new version key while the write is still uncommitted — a concurrent
        // reader would repopulate the cache from pre-commit state and serve it for the
        // full hour. afterCommit() also drops the bump on rollback, and runs immediately
        // when no transaction is open.
        DB::afterCommit(function () {
            // increment() on a missing key lands on 1, which equals the read default
            // below — so the first write would silently fail to invalidate.
            Cache::add('payroll_version', 1, 3600);
            Cache::increment('payroll_version');
        });
    }

    /**
     * consolidated() and deductionsLog() read tables that are branch-scoped (the payroll
     * models carry BelongsToBranch, the ledger is filtered through employees), but the
     * interface carries no branch argument. The key takes the branch from the request so
     * one branch's accountant is never served another branch's sheet.
     */
    private function branchKey(): string
    {
        return (string) (request()->user()?->employee?->branch_id ?? 0);
    }

    public function consolidated(int $month, int $year): array
    {
        $version = Cache::get('payroll_version', 1);

        return Cache::remember("payroll_consolidated_v{$version}_{$this->branchKey()}_{$month}_{$year}", 3600,
            fn () => $this->innerService->consolidated($month, $year));
    }

    public function submitForApproval(int $month, int $year): int
    {
        $result = $this->innerService->submitForApproval($month, $year);
        $this->bump();

        return $result;
    }

    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('payroll_version', 1);
        $page = request()->integer('page', 1);
        $key = 'payroll_deductions_v'.$version.'_'.$this->branchKey().'_'
            .md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->deductionsLog($filters, $perPage));
    }

    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $result = $this->innerService->payout($teacherId, $branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    /** Delegated uncached: a timesheet is read straight off the session rows. */
    public function timesheet(int $teacherId, string $startDate, string $endDate): array
    {
        return $this->innerService->timesheet($teacherId, $startDate, $endDate);
    }

    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance
    {
        $result = $this->innerService->requestAdvance($branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance
    {
        $result = $this->innerService->actionAdvance($advanceId, $employeeId, $action);
        $this->bump();

        return $result;
    }
}
