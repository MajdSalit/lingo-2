<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Services\Accountant\AccountantPayrollService;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountantPayrollServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        $this->teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        EmployeePayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'month' => 8, 'year' => 2026, 'base_salary' => 12000000,
            'total_commissions' => 1500000, 'total_deductions' => 300000,
            'net_pay' => 13200000, 'status' => 'draft',
        ]);
        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'month' => 8, 'year' => 2026,
            'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
            'gross_salary' => 27000000, 'net_salary' => 27000000, 'status' => 'draft',
        ]);
    }

    /**
     * Task 9 injects the treasury into payout() and actionAdvance(); the dependency is
     * taken now so no later task has to edit every instantiation in this file.
     */
    private function service(): AccountantPayrollService
    {
        return new AccountantPayrollService(new TreasuryService(new ExchangeRateService));
    }

    public function test_the_consolidated_sheet_returns_both_tables_with_the_overall_status(): void
    {
        $sheet = $this->service()->consolidated(8, 2026);

        $this->assertSame('draft', $sheet['approval_status']);
        $this->assertCount(1, $sheet['staff']);
        $this->assertCount(1, $sheet['teachers']);
        $this->assertSame(13200000.0, (float) $sheet['staff'][0]['net_pay_syp_new']);
    }

    public function test_submitting_flips_only_drafts_and_reports_the_count(): void
    {
        $moved = $this->service()->submitForApproval(8, 2026);

        $this->assertSame(2, $moved);
        $this->assertSame('pending_approval', $this->service()->consolidated(8, 2026)['approval_status']);
        $this->assertDatabaseHas('employee_payrolls', ['status' => 'pending_approval']);
        $this->assertDatabaseHas('teacher_payrolls', ['status' => 'pending_approval']);
    }

    public function test_submitting_twice_moves_nothing_the_second_time(): void
    {
        $this->service()->submitForApproval(8, 2026);

        $this->assertSame(0, $this->service()->submitForApproval(8, 2026));
    }

    public function test_an_approved_month_is_never_dragged_back_to_pending(): void
    {
        EmployeePayroll::withoutGlobalScopes()->where('employee_id', $this->employee->id)
            ->update(['status' => 'approved']);

        $moved = $this->service()->submitForApproval(8, 2026);

        // Only the teacher draft moved; the approved staff row stayed approved.
        $this->assertSame(1, $moved);
        $this->assertDatabaseHas('employee_payrolls', ['status' => 'approved']);
        $this->assertDatabaseMissing('employee_payrolls', ['status' => 'pending_approval']);
    }

    public function test_the_deductions_log_reads_negative_ledger_entries(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => -300000,
            'description' => 'Late arrival deduction',
        ]);
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => 500000,
            'description' => 'Commission',
        ]);

        $page = $this->service()->deductionsLog([], 15);

        // Only the negative row is a deduction.
        $this->assertCount(1, $page->items());
        $this->assertSame('Late arrival deduction', $page->items()[0]->description);
    }

    /**
     * Was a placeholder asserting the Task-9 methods threw. They are implemented now, so
     * it asserts the seam is live instead of deleting the coverage outright; the money
     * paths themselves are covered in PayrollAdvanceTest.
     */
    public function test_the_remaining_payroll_methods_are_wired_up(): void
    {
        $sheet = $this->service()->timesheet($this->teacher->id, '2026-08-01', '2026-08-31');

        $this->assertSame($this->teacher->id, $sheet['teacher_id']);
        $this->assertSame(0, $sheet['total_sessions']);
    }
}
