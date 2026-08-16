<?php

namespace App\Decorators\Accountant\AccountantPayrollService;

use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use App\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CachedAccountantPayrollService implements AccountantPayrollServiceInterface
{
    public function __construct(private AccountantPayrollServiceInterface $innerService) {}

    /**
     * @param  string  ...$keys  version counters to orphan; defaults to the sheet's own.
     */
    private function bump(string ...$keys): void
    {
        // `payroll_version` keys the consolidated sheet and the deductions log;
        // `payroll_period_version` keys the approval ladder's own state (spec §5). They
        // are separate counters because approving August changes neither payslip nor
        // ledger line, and bumping the sheet for it would throw away every cached page in
        // the role for a row nobody's totals depend on.
        $keys = $keys === [] ? ['payroll_version'] : $keys;

        // Deferred to the OUTERMOST commit: submitForApproval() and Task 9's money
        // writes run inside their own transaction, and bumping mid-transaction would
        // publish a new version key while the write is still uncommitted — a concurrent
        // reader would repopulate the cache from pre-commit state and serve it for the
        // full hour. afterCommit() also drops the bump on rollback, and runs immediately
        // when no transaction is open.
        DB::afterCommit(function () use ($keys) {
            foreach ($keys as $key) {
                // increment() on a missing key lands on 1, which equals the read default
                // below — so the first write would silently fail to invalidate.
                Cache::add($key, 1, 3600);
                Cache::increment($key);
            }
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

    public function submitForApproval(int $month, int $year, ?int $branchId = null, ?int $employeeId = null): int
    {
        $result = $this->innerService->submitForApproval($month, $year, $branchId, $employeeId);
        // Both: the payslips moved AND, when a branch was named, the period row opened.
        $this->bump('payroll_version', 'payroll_period_version');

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

    // ---- Phase 4: the approval ladder and the two per-record operations -----------------
    //
    // None of these is cached. Every one of them is a state change the caller is standing
    // in front of — an accountant who has just approved August and is looking at the
    // screen that says so — and a cached answer here would be the previous rung.

    public function approvePeriod(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod
    {
        $result = $this->innerService->approvePeriod($month, $year, $branchId, $employeeId);
        $this->bump('payroll_period_version');

        return $result;
    }

    public function rejectPeriod(int $month, int $year, int $branchId, int $employeeId, string $reason): PayrollPeriod
    {
        $result = $this->innerService->rejectPeriod($month, $year, $branchId, $employeeId, $reason);
        $this->bump('payroll_period_version');

        return $result;
    }

    public function requestFunds(int $month, int $year, int $branchId, int $employeeId, ?float $amount = null): PayrollPeriod
    {
        $result = $this->innerService->requestFunds($month, $year, $branchId, $employeeId, $amount);
        $this->bump('payroll_period_version');

        return $result;
    }

    public function recordFundsTransfer(int $month, int $year, int $branchId, int $employeeId, float $amount): PayrollPeriod
    {
        $result = $this->innerService->recordFundsTransfer($month, $year, $branchId, $employeeId, $amount);
        $this->bump('payroll_period_version');

        return $result;
    }

    public function confirmFunds(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod
    {
        $result = $this->innerService->confirmFunds($month, $year, $branchId, $employeeId);
        $this->bump('payroll_period_version');

        return $result;
    }

    public function updateRecord(string $recordId, array $data, int $branchId, int $employeeId): Model
    {
        $result = $this->innerService->updateRecord($recordId, $data, $branchId, $employeeId);
        // The sheet's figures moved, so `payroll_version` as well: consolidated() would
        // otherwise serve the pre-edit net for the full hour.
        $this->bump('payroll_version', 'payroll_period_version');

        return $result;
    }

    public function payRecord(string $recordId, array $data, int $branchId, int $employeeId): Model
    {
        $result = $this->innerService->payRecord($recordId, $data, $branchId, $employeeId);
        // All three (spec §5): the payslip's status is on the sheet, the period may have
        // reached `paid`, and cash left the drawer. Phase 1 shipped a cross-service
        // staleness bug by missing exactly this kind of bump.
        $this->bump('payroll_version', 'payroll_period_version', 'treasury_version');

        return $result;
    }
}
