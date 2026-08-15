<?php

namespace App\Services\Accountant;

use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use App\Models\TeacherPayroll;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Override;

class AccountantPayrollService implements AccountantPayrollServiceInterface
{
    /**
     * Task 9's payout() and actionAdvance() move real money and must go through the
     * treasury's single write path. The dependency is taken now so adding those
     * methods later is not also a rewrite of every instantiation in the tests.
     */
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
    ) {}

    #[Override]
    public function consolidated(int $month, int $year): array
    {
        // Both payroll models use BelongsToBranch.
        $staff = EmployeePayroll::with('employee.user')
            ->where('month', $month)->where('year', $year)->get();

        $teachers = TeacherPayroll::with('teacher.employee.user')
            ->where('month', $month)->where('year', $year)->get();

        $statuses = $staff->pluck('status')->merge($teachers->pluck('status'))->unique();

        return [
            'month' => $month,
            'year' => $year,
            // The sheet is only as advanced as its least-advanced row.
            'approval_status' => match (true) {
                $statuses->isEmpty() => 'empty',
                $statuses->contains('draft') => 'draft',
                $statuses->contains('pending_approval') => 'pending_approval',
                $statuses->contains('approved') => 'approved',
                default => 'paid',
            },
            'staff' => $staff->map(fn (EmployeePayroll $row) => [
                'id' => $row->id,
                'employee_id' => $row->employee_id,
                'staff_name' => $this->fullName($row->employee?->user),
                'base_salary_syp_new' => (float) $row->base_salary,
                'commissions_syp_new' => (float) $row->total_commissions,
                'deductions_syp_new' => (float) $row->total_deductions,
                'net_pay_syp_new' => (float) $row->net_pay,
                'status' => $row->status,
            ])->values()->all(),
            'teachers' => $teachers->map(fn (TeacherPayroll $row) => [
                'id' => $row->id,
                'teacher_id' => $row->teacher_id,
                'staff_name' => $this->fullName($row->teacher?->employee?->user),
                'sessions' => (int) $row->total_singular_sessions + (int) $row->total_plural_sessions,
                'gross_salary_syp_new' => (float) $row->gross_salary,
                'advance_syp_new' => (float) $row->advance_amount,
                'deductions_syp_new' => (float) $row->deductions,
                'net_salary_syp_new' => (float) $row->net_salary,
                'status' => $row->status,
            ])->values()->all(),
        ];
    }

    /** User has no `name` column or accessor — only first/middle/last. */
    private function fullName(?User $user): ?string
    {
        return $user ? trim("{$user->first_name} {$user->last_name}") : null;
    }

    #[Override]
    public function submitForApproval(int $month, int $year): int
    {
        return DB::transaction(function () use ($month, $year) {
            // Only drafts move. An approved row must never be dragged back.
            $staff = EmployeePayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            $teachers = TeacherPayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            return $staff + $teachers;
        });
    }

    #[Override]
    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // employee_ledgers has no branch_id and no BelongsToBranch, so the branch filter
        // is applied by joining through employees, which does carry the trait.
        $query = EmployeeLedger::with('employee.user')
            ->whereHas('employee')
            ->where('amount', '<', 0)
            ->latest('id');

        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        return $query->paginate($perPage);
    }

    #[Override]
    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        throw new \RuntimeException('Not implemented until Task 9.');
    }

    #[Override]
    public function timesheet(int $teacherId, string $startDate, string $endDate): array
    {
        throw new \RuntimeException('Not implemented until Task 9.');
    }

    #[Override]
    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance
    {
        throw new \RuntimeException('Not implemented until Task 9.');
    }

    #[Override]
    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance
    {
        throw new \RuntimeException('Not implemented until Task 9.');
    }
}
