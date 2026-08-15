<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayrollEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $user = User::factory()->create(['first_name' => 'Rana', 'last_name' => 'Haddad']);
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $this->branch->id,
        ]);
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        EmployeePayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'month' => 8, 'year' => 2026, 'base_salary' => 12000000,
            'total_commissions' => 1500000, 'total_deductions' => 300000,
            'net_pay' => 13200000, 'status' => 'draft',
        ]);
        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $teacher->id,
            'month' => 8, 'year' => 2026,
            'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
            'total_singular_sessions' => 4, 'total_plural_sessions' => 6,
            'gross_salary' => 27000000, 'advance_amount' => 2000000,
            'deductions' => 0, 'net_salary' => 25000000, 'status' => 'draft',
        ]);

        Sanctum::actingAs($user);
    }

    public function test_the_consolidated_sheet_comes_back_with_both_sides_and_the_overall_status(): void
    {
        $this->getJson('/api/accountant/payroll/consolidated?month=8&year=2026')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.approval_status', 'draft')
            ->assertJsonCount(1, 'data.staff')
            ->assertJsonCount(1, 'data.teachers')
            ->assertJsonPath('data.staff.0.staff_name', 'Rana Haddad')
            ->assertJsonPath('data.staff.0.net_pay_syp_new', 13200000)
            ->assertJsonPath('data.teachers.0.sessions', 10)
            ->assertJsonPath('data.totals.teachers_net_salary_syp_new', 25000000)
            ->assertJsonMissingPath('data.staff.0.net_pay_syp_old');
    }

    public function test_the_sheet_defaults_to_the_current_month_when_no_period_is_given(): void
    {
        // The seeded rows are August 2026, so today's month has nothing in it.
        $this->getJson('/api/accountant/payroll/consolidated')
            ->assertOk()
            ->assertJsonPath('data.month', (int) now()->month)
            ->assertJsonPath('data.year', (int) now()->year);
    }

    public function test_submitting_moves_the_sheet_to_pending_approval(): void
    {
        $this->postJson('/api/accountant/payroll/consolidated/submit-for-approval', ['month' => 8, 'year' => 2026])
            ->assertOk()
            ->assertJsonPath('data.submitted_count', 2)
            ->assertJsonPath('data.sheet.approval_status', 'pending_approval');

        $this->getJson('/api/accountant/payroll/consolidated?month=8&year=2026')
            ->assertOk()
            ->assertJsonPath('data.approval_status', 'pending_approval');

        $this->assertDatabaseHas('employee_payrolls', ['status' => 'pending_approval']);
        $this->assertDatabaseHas('teacher_payrolls', ['status' => 'pending_approval']);
    }

    public function test_submitting_bumps_the_version_counter_so_the_cached_sheet_is_orphaned(): void
    {
        Cache::flush();

        $this->getJson('/api/accountant/payroll/consolidated?month=8&year=2026')->assertOk();
        $branch = $this->branch->id;
        $this->assertTrue(Cache::has("payroll_consolidated_v1_{$branch}_8_2026"));

        $this->postJson('/api/accountant/payroll/consolidated/submit-for-approval', ['month' => 8, 'year' => 2026])
            ->assertOk();

        // The counter moved, so the old page is unreachable rather than merely stale.
        $this->assertSame(2, (int) Cache::get('payroll_version'));

        $this->getJson('/api/accountant/payroll/consolidated?month=8&year=2026')->assertOk();
        $this->assertTrue(Cache::has("payroll_consolidated_v2_{$branch}_8_2026"));
    }

    public function test_the_deductions_log_returns_only_negative_ledger_rows(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => -300000,
            'description' => 'Late arrival deduction',
        ]);
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => 500000,
            'description' => 'Commission',
        ]);

        $this->getJson('/api/accountant/payroll/deductions-log')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.description', 'Late arrival deduction')
            ->assertJsonPath('data.0.amount_syp_new', -300000)
            ->assertJsonPath('data.0.staff_name', 'Rana Haddad')
            ->assertJsonPath('pagination.total_items', 1);
    }

    public function test_an_accountant_with_no_branch_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/payroll/consolidated')
            ->assertStatus(403)
            ->assertJsonPath('status', false);
    }
}
