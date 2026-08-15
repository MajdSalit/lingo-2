<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\PayrollAdvanceStatus;
use App\Enums\SessionType;
use App\Enums\TreasuryCategory;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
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
use App\Services\Accountant\AccountantPayrollService;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PayrollAdvanceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Teacher $teacher;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);

        // record() locks an active drawer and converts USD, so both must exist before
        // any money moves — without them every approval dies in firstOrFail().
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->teacher = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => $this->branch->id,
                'user_id' => User::factory()->create(['first_name' => 'Nour', 'last_name' => 'Sabbagh'])->id,
            ])->id,
        ]);

        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => '2026-08-01',
            'paid' => 0, 'total_price' => 1000000,
        ]);
    }

    private function service(): AccountantPayrollService
    {
        return new AccountantPayrollService(new TreasuryService(new ExchangeRateService));
    }

    /** lesson_plans is the only link from a reservation to a teacher — there is no teacher_id on the reservation. */
    private function reservation(string $date, AttendanceStatus $status): StudentSessionReservation
    {
        $plan = LessonPlan::create([
            'teacher_id' => $this->teacher->id,
            'plan_date' => substr($date, 0, 10),
        ]);

        return StudentSessionReservation::create([
            'lesson_plan_id' => $plan->id,
            'student_course_id' => $this->enrolment->id,
            'session_date' => $date,
            'session_type' => SessionType::ON_SITE->value,
            'attended' => $status->value,
        ]);
    }

    public function test_an_advance_starts_pending(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);

        $this->assertSame(PayrollAdvanceStatus::PENDING, $advance->status);
        $this->assertNull($advance->actioned_at);
        // Requesting is paperwork, not a payment.
        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_approving_stamps_who_and_when_and_writes_an_expense(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);

        $approved = $this->service()->actionAdvance($advance->id, $this->employee->id, 'approve');

        $this->assertSame(PayrollAdvanceStatus::APPROVED, $approved->status);
        $this->assertNotNull($approved->actioned_at);
        $this->assertSame($this->employee->id, $approved->actioned_by);
        // Cash left the drawer, so the treasury must show it.
        $this->assertDatabaseHas('main_treasury_logs', [
            'category' => TreasuryCategory::PAYROLL_ADVANCE->value,
            'transaction_type' => 'expense',
            'source_type' => 'payroll_advances',
            'source_id' => $advance->id,
            'paid_syp_new' => 1500000,
        ]);
        // The drawer itself moved, not just the log.
        $this->assertSame(-1500000.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);
    }

    public function test_rejecting_moves_no_money(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);

        $rejected = $this->service()->actionAdvance($advance->id, $this->employee->id, 'reject');

        $this->assertSame(PayrollAdvanceStatus::REJECTED, $rejected->status);
        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_an_already_actioned_advance_cannot_be_actioned_again(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);
        $this->service()->actionAdvance($advance->id, $this->employee->id, 'approve');

        try {
            $this->service()->actionAdvance($advance->id, $this->employee->id, 'reject');
            $this->fail('A second action on the same advance should have been refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('advance', $e->errors());
        }

        // The refusal has to be total: no second withdrawal, and the row is untouched.
        $this->assertDatabaseCount('main_treasury_logs', 1);
        $this->assertSame(PayrollAdvanceStatus::APPROVED, $advance->fresh()->status);
    }

    public function test_an_advance_can_be_raised_for_a_teacher_instead_of_a_staff_member(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'teacher_id' => $this->teacher->id, 'amount' => 900000, 'reason' => 'Travel',
        ]);

        $this->assertNull($advance->employee_id);
        $this->assertSame($this->teacher->id, $advance->teacher_id);
        $this->assertSame($this->employee->id, $advance->requested_by);
    }

    public function test_the_timesheet_counts_only_sessions_actually_attended_in_the_window(): void
    {
        TeacherSessionPrice::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'plural_session_price' => 300000, 'dual_session_price' => 500000,
        ]);

        $this->reservation('2026-08-05 10:00:00', AttendanceStatus::ATTENDED);
        $this->reservation('2026-08-20 10:00:00', AttendanceStatus::ATTENDED);
        // Booked but never held — a scheduled row is not work done.
        $this->reservation('2026-08-25 10:00:00', AttendanceStatus::SCHEDULED);
        $this->reservation('2026-08-26 10:00:00', AttendanceStatus::ABSENT);
        // Outside the window entirely.
        $this->reservation('2026-07-15 10:00:00', AttendanceStatus::ATTENDED);

        $sheet = $this->service()->timesheet($this->teacher->id, '2026-08-01', '2026-08-31');

        $this->assertSame(2, $sheet['total_sessions']);
        $this->assertSame('Nour Sabbagh', $sheet['teacher_name']);
        $this->assertSame(300000.0, $sheet['session_price_syp_new']);
        $this->assertSame(600000.0, $sheet['total_earned_syp_new']);
        $this->assertSame(0.0, $sheet['total_paid_syp_new']);
        $this->assertSame(600000.0, $sheet['remaining_balance_syp_new']);
        // Stubbed until teachers are priced per hour, but the contract requires the key.
        $this->assertArrayHasKey('hourly_rate_syp_new', $sheet);
    }

    public function test_the_timesheet_includes_a_session_held_on_the_closing_day(): void
    {
        TeacherSessionPrice::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'plural_session_price' => 300000, 'dual_session_price' => 500000,
        ]);

        // session_date is a dateTime; a plain BETWEEN against '2026-08-31' would cut
        // this off at midnight and lose the last day's work.
        $this->reservation('2026-08-31 18:30:00', AttendanceStatus::ATTENDED);

        $this->assertSame(1, $this->service()->timesheet($this->teacher->id, '2026-08-01', '2026-08-31')['total_sessions']);
    }

    public function test_the_timesheet_nets_off_what_has_already_been_paid(): void
    {
        TeacherSessionPrice::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'plural_session_price' => 300000, 'dual_session_price' => 500000,
        ]);
        $this->reservation('2026-08-05 10:00:00', AttendanceStatus::ATTENDED);
        $this->reservation('2026-08-06 10:00:00', AttendanceStatus::ATTENDED);

        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'month' => 8, 'year' => 2026, 'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
            'gross_salary' => 600000, 'net_salary' => 400000, 'status' => 'paid',
        ]);

        $sheet = $this->service()->timesheet($this->teacher->id, '2026-08-01', '2026-08-31');

        $this->assertSame(400000.0, $sheet['total_paid_syp_new']);
        $this->assertSame(200000.0, $sheet['remaining_balance_syp_new']);
    }

    public function test_paying_out_an_instructor_writes_an_expense_and_marks_the_month_paid(): void
    {
        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'month' => 8, 'year' => 2026, 'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
            'gross_salary' => 600000, 'net_salary' => 600000, 'status' => 'approved',
        ]);

        $log = $this->service()->payout($this->teacher->id, $this->branch->id, $this->employee->id, [
            'paid_syp_new' => 600000, 'paid_usd' => 0,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ]);

        $this->assertSame(600000.0, (float) $log->amount);
        $this->assertDatabaseHas('main_treasury_logs', [
            'id' => $log->id,
            'category' => TreasuryCategory::INSTRUCTOR_PAYOUT->value,
            'transaction_type' => 'expense',
            'source_type' => 'teachers',
            'source_id' => $this->teacher->id,
        ]);
        // The drawer and the consolidated sheet must tell the same story.
        $this->assertDatabaseHas('teacher_payrolls', [
            'teacher_id' => $this->teacher->id, 'month' => 8, 'year' => 2026, 'status' => 'paid',
        ]);
    }

    public function test_a_payout_is_still_recorded_when_no_payroll_row_exists_for_the_period(): void
    {
        $log = $this->service()->payout($this->teacher->id, $this->branch->id, $this->employee->id, [
            'paid_syp_new' => 250000,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ]);

        $this->assertSame(250000.0, (float) $log->amount);
        $this->assertDatabaseCount('teacher_payrolls', 0);
    }

    public function test_a_payout_with_no_exchange_rate_refuses_the_usd_leg(): void
    {
        ExchangeRate::query()->delete();

        $this->expectException(ValidationException::class);

        $this->service()->payout($this->teacher->id, $this->branch->id, $this->employee->id, [
            'paid_usd' => 100, 'paid_syp_new' => 0,
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
        ]);
    }
}
