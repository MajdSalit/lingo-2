<?php

namespace Tests\Feature\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use App\Enums\TreasuryCategory;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\ExchangeRate;
use App\Models\LessonPlan;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Models\TeacherSessionPrice;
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

    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $user = User::factory()->create(['first_name' => 'Rana', 'last_name' => 'Haddad']);
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $this->branch->id,
        ]);
        $this->teacher = $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => $this->branch->id,
                'user_id' => User::factory()->create(['first_name' => 'Nour', 'last_name' => 'Sabbagh'])->id,
            ])->id,
        ]);

        // The payout and advance endpoints move real cash, and record() locks an active
        // drawer and reads the rate before it writes anything.
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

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

    public function test_paying_out_an_instructor_returns_201_and_marks_the_month_paid(): void
    {
        // Only an approved row may be paid, so the sheet is walked up the ladder first.
        TeacherPayroll::withoutGlobalScopes()->where('teacher_id', $this->teacher->id)
            ->update(['status' => 'approved']);

        $this->postJson("/api/accountant/financials/instructors/{$this->teacher->id}/payout", [
            'paid_syp_new' => 25000000, 'paid_usd' => 0,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ])
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.type', 'expense')
            ->assertJsonPath('data.category', TreasuryCategory::INSTRUCTOR_PAYOUT->value)
            ->assertJsonPath('data.total_amount_syp_new', 25000000)
            ->assertJsonMissingPath('data.total_amount_syp_old');

        $this->assertDatabaseHas('teacher_payrolls', [
            'teacher_id' => $this->teacher->id, 'month' => 8, 'year' => 2026, 'status' => 'paid',
        ]);
    }

    public function test_a_payout_with_an_end_date_before_the_start_is_rejected(): void
    {
        $this->postJson("/api/accountant/financials/instructors/{$this->teacher->id}/payout", [
            'paid_syp_new' => 100000,
            'period_start_date' => '2026-08-31', 'period_end_date' => '2026-08-01',
        ])->assertStatus(422)->assertJsonValidationErrors('period_end_date');

        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_the_timesheet_reports_attended_sessions_for_the_window(): void
    {
        TeacherSessionPrice::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'plural_session_price' => 300000, 'dual_session_price' => 500000,
        ]);
        $enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => '2026-08-01',
            'paid' => 0, 'total_price' => 1000000,
        ]);
        $plan = LessonPlan::create(['teacher_id' => $this->teacher->id, 'plan_date' => '2026-08-05']);

        foreach ([AttendanceStatus::ATTENDED, AttendanceStatus::ATTENDED, AttendanceStatus::SCHEDULED] as $status) {
            StudentSessionReservation::create([
                'lesson_plan_id' => $plan->id, 'student_course_id' => $enrolment->id,
                'session_date' => '2026-08-05 10:00:00',
                'session_type' => SessionType::ON_SITE->value, 'attended' => $status->value,
            ]);
        }

        $this->getJson("/api/accountant/instructors/{$this->teacher->id}/timesheet?start_date=2026-08-01&end_date=2026-08-31")
            ->assertOk()
            ->assertJsonPath('data.total_sessions', 2)
            ->assertJsonPath('data.teacher_name', 'Nour Sabbagh')
            ->assertJsonPath('data.total_earned_syp_new', 600000)
            // Stubbed until teachers are priced per hour, but the contract requires it.
            ->assertJsonPath('data.hourly_rate_syp_new', 600000);
    }

    public function test_requesting_an_advance_returns_201_and_moves_no_money(): void
    {
        $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount_syp_new', 1500000)
            ->assertJsonPath('data.recipient_name', 'Rana Haddad')
            ->assertJsonPath('data.actioned_at', null);

        // Asking is not paying.
        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_an_advance_naming_neither_a_staff_member_nor_a_teacher_is_rejected(): void
    {
        $this->postJson('/api/accountant/payroll/advances', ['amount' => 1500000, 'reason' => 'Emergency'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['employee_id', 'teacher_id']);
    }

    public function test_a_zero_advance_is_rejected(): void
    {
        $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 0, 'reason' => 'Nothing',
        ])->assertStatus(422)->assertJsonValidationErrors('amount');
    }

    public function test_approving_an_advance_takes_the_cash_out_of_the_drawer(): void
    {
        $id = $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->json('data.id');

        $this->putJson("/api/accountant/payroll/advances/{$id}/action", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.actioned_by', $this->employee->id);

        $this->assertDatabaseHas('main_treasury_logs', [
            'category' => TreasuryCategory::PAYROLL_ADVANCE->value,
            'transaction_type' => 'expense',
            'source_type' => 'payroll_advances', 'source_id' => $id,
        ]);
        $this->assertSame(-1500000.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);
    }

    public function test_rejecting_an_advance_leaves_the_drawer_alone(): void
    {
        $id = $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->json('data.id');

        $this->putJson("/api/accountant/payroll/advances/{$id}/action", ['action' => 'reject'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_an_advance_cannot_be_actioned_twice_over_http(): void
    {
        $id = $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->json('data.id');

        $this->putJson("/api/accountant/payroll/advances/{$id}/action", ['action' => 'approve'])->assertOk();
        $this->putJson("/api/accountant/payroll/advances/{$id}/action", ['action' => 'approve'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('advance');

        // One request, one withdrawal.
        $this->assertDatabaseCount('main_treasury_logs', 1);
    }

    public function test_an_unrecognised_action_is_refused_rather_than_treated_as_a_rejection(): void
    {
        $id = $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->json('data.id');

        $this->putJson("/api/accountant/payroll/advances/{$id}/action", ['action' => 'cancel'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('action');

        $this->assertDatabaseHas('payroll_advances', ['id' => $id, 'status' => 'pending']);
    }

    public function test_advancing_money_bumps_the_version_counter_so_the_cached_sheet_is_orphaned(): void
    {
        Cache::flush();

        $this->getJson('/api/accountant/payroll/consolidated?month=8&year=2026')->assertOk();
        $branch = $this->branch->id;
        $this->assertTrue(Cache::has("payroll_consolidated_v1_{$branch}_8_2026"));

        $id = $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->json('data.id');
        $this->assertSame(2, (int) Cache::get('payroll_version'));

        $this->putJson("/api/accountant/payroll/advances/{$id}/action", ['action' => 'approve'])->assertOk();
        $this->assertSame(3, (int) Cache::get('payroll_version'));

        $this->getJson('/api/accountant/payroll/consolidated?month=8&year=2026')->assertOk();
        $this->assertTrue(Cache::has("payroll_consolidated_v3_{$branch}_8_2026"));
    }

    public function test_an_accountant_with_no_branch_cannot_move_payroll_money(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->assertStatus(403)->assertJsonPath('status', false);

        $this->assertDatabaseCount('payroll_advances', 0);
    }

    public function test_a_payout_for_a_teacher_that_does_not_exist_is_404_and_leaves_the_drawer_alone(): void
    {
        $this->postJson('/api/accountant/financials/instructors/999999/payout', [
            'paid_syp_new' => 25000000,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ])->assertStatus(404);

        // No voucher, and nothing debited against a source_id nothing can reconcile.
        $this->assertDatabaseCount('main_treasury_logs', 0);
        $this->assertSame(0.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);
    }

    public function test_a_payout_leaves_a_sheet_that_is_not_approved_alone_but_still_records_the_money(): void
    {
        // The seeded row is still `draft`. Flipping it to `paid` here would strand it:
        // submitForApproval() only picks up drafts, so it could never re-enter the ladder.
        $this->postJson("/api/accountant/financials/instructors/{$this->teacher->id}/payout", [
            'paid_syp_new' => 25000000,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ])->assertStatus(201);

        $this->assertDatabaseHas('teacher_payrolls', [
            'teacher_id' => $this->teacher->id, 'month' => 8, 'year' => 2026, 'status' => 'draft',
        ]);
        // The cashier is never blocked by the state of the sheet.
        $this->assertDatabaseCount('main_treasury_logs', 1);
    }

    public function test_a_payout_spanning_two_months_marks_every_approved_month_in_the_window(): void
    {
        TeacherPayroll::withoutGlobalScopes()->where('teacher_id', $this->teacher->id)
            ->update(['status' => 'approved']);
        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'month' => 7, 'year' => 2026,
            'start_date' => '2026-07-01', 'end_date' => '2026-07-31',
            'gross_salary' => 10000000, 'net_salary' => 10000000, 'status' => 'approved',
        ]);

        $this->postJson("/api/accountant/financials/instructors/{$this->teacher->id}/payout", [
            'paid_syp_new' => 35000000,
            'period_start_date' => '2026-07-01', 'period_end_date' => '2026-08-31',
        ])->assertStatus(201);

        // One payment, both months settled — half a sheet claiming to be unpaid is a lie.
        $this->assertDatabaseHas('teacher_payrolls', [
            'teacher_id' => $this->teacher->id, 'month' => 7, 'year' => 2026, 'status' => 'paid',
        ]);
        $this->assertDatabaseHas('teacher_payrolls', [
            'teacher_id' => $this->teacher->id, 'month' => 8, 'year' => 2026, 'status' => 'paid',
        ]);
    }

    public function test_the_timesheet_counts_a_paid_month_whose_window_only_overlaps_the_query(): void
    {
        TeacherPayroll::withoutGlobalScopes()->where('teacher_id', $this->teacher->id)
            ->update(['status' => 'paid']);

        // The row starts 2026-08-01, outside this window. Missing it reported the month
        // as wholly unpaid and invited a second payment.
        $this->getJson("/api/accountant/instructors/{$this->teacher->id}/timesheet?start_date=2026-08-05&end_date=2026-08-20")
            ->assertOk()
            ->assertJsonPath('data.total_paid_syp_new', 25000000)
            ->assertJsonPath('data.remaining_balance_syp_new', -25000000);
    }

    public function test_an_advance_naming_both_a_staff_member_and_a_teacher_is_rejected(): void
    {
        $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $this->employee->id, 'teacher_id' => $this->teacher->id,
            'amount' => 1500000, 'reason' => 'Emergency',
        ])->assertStatus(422)->assertJsonValidationErrors(['employee_id', 'teacher_id']);

        // Both columns populated would leave the resource silently preferring the employee.
        $this->assertDatabaseCount('payroll_advances', 0);
    }

    public function test_an_advance_cannot_be_raised_for_another_branch_employee(): void
    {
        $outsider = Employee::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $this->postJson('/api/accountant/payroll/advances', [
            'employee_id' => $outsider->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->assertStatus(422)->assertJsonValidationErrors('employee_id');

        $this->assertDatabaseCount('payroll_advances', 0);
    }

    public function test_an_advance_cannot_be_raised_for_another_branch_teacher(): void
    {
        $outsider = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => Branch::factory()->create()->id,
            ])->id,
        ]);

        $this->postJson('/api/accountant/payroll/advances', [
            'teacher_id' => $outsider->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ])->assertStatus(422)->assertJsonValidationErrors('teacher_id');

        $this->assertDatabaseCount('payroll_advances', 0);
    }

    /**
     * The other half of the hole StorePayrollAdvanceRequest closed, and the more
     * expensive half: a payout moves considerably more cash than an advance, and the id
     * arrives as a ROUTE PARAMETER, so no exists: rule stands between the request and
     * Teacher::findOrFail(). Left institute-wide, an accountant in branch A paid a
     * branch-B teacher out of A's drawer — and the TeacherPayroll flip that follows IS
     * branch-scoped, so the cash left A with nothing on any sheet recording it while B
     * could still pay the same teacher.
     *
     * 404, not 422: the id is a route parameter, and an unknown teacher already answers
     * 404 here.
     */
    public function test_a_payout_for_another_branch_teacher_is_404_and_leaves_the_drawer_alone(): void
    {
        $outsider = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => Branch::factory()->create()->id,
            ])->id,
        ]);

        $this->postJson("/api/accountant/financials/instructors/{$outsider->id}/payout", [
            'paid_syp_new' => 25000000,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ])->assertStatus(404);

        $this->assertDatabaseCount('main_treasury_logs', 0);
        $this->assertSame(0.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);
    }

    /** The same unscoped read on the reporting side. No cash, but it is still branch-B earnings. */
    public function test_a_timesheet_for_another_branch_teacher_is_404(): void
    {
        $outsider = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => Branch::factory()->create()->id,
            ])->id,
        ]);

        $this->getJson("/api/accountant/instructors/{$outsider->id}/timesheet"
            .'?start_date=2026-08-01&end_date=2026-08-31')->assertStatus(404);
    }
}
