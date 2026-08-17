<?php

namespace Tests\Feature\Admin;

use App\Enums\AttendanceStatus;
use App\Enums\PayrollApprovalStatus;
use App\Enums\SessionType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\EmployeePayroll;
use App\Models\Language;
use App\Models\LanguageSessionDuration;
use App\Models\LessonPlan;
use App\Models\Level;
use App\Models\PayrollPeriod;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Models\TeacherSessionPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin payroll (spec §3, §5.1).
 *
 * Fixture, stated once so every expected figure below is checkable by hand:
 *
 *   language "English", session duration 60 minutes
 *   teacher Ahmad Ali, plural_session_price 12000, dual_session_price 20000
 *   teacher_payrolls row for 11/2025: singular 12, plural 30,
 *                                     deductions 6000, status 'approved'
 *
 *   grossTotal = 12 × 12000 + 30 × 20000 = 144000 + 600000 = 744000
 *   4 attended 60-minute sessions in the month -> totalHours = 4
 *   hourRate   = 744000 / 4 = 186000
 *   netSalary  = 744000 - 6000 = 738000
 */
class AdminPayrollEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $user;

    private Employee $employee;

    private Teacher $teacher;

    private Teacher $otherTeacher;

    private Language $english;

    private StudentCourse $enrolment;

    private LessonPlan $lessonPlan;

    /** The four attended session dates. 2025-11-01 is a Saturday. */
    private const SESSION_DATES = ['2025-11-01', '2025-11-02', '2025-11-04', '2025-11-05'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();

        $this->user = User::factory()->create(['first_name' => 'Rana', 'middle_name' => '', 'last_name' => 'Haddad']);
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->branch->id,
        ]);

        $this->english = Language::factory()->create(['name' => 'English']);
        LanguageSessionDuration::create([
            'language_id' => $this->english->id, 'duration_minutes' => 60,
        ]);

        $course = Course::factory()->create([
            'branch_id' => $this->branch->id,
            'language_id' => $this->english->id,
            'level_id' => Level::factory()->create()->id,
        ]);

        $this->teacher = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => $this->branch->id,
                'user_id' => User::factory()->create([
                    'first_name' => 'Ahmad', 'middle_name' => '', 'last_name' => 'Ali',
                ])->id,
            ])->id,
        ]);

        TeacherSessionPrice::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'teacher_id' => $this->teacher->id,
            'plural_session_price' => 12000,
            'dual_session_price' => 20000,
        ]);

        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'teacher_id' => $this->teacher->id,
            'month' => 11, 'year' => 2025,
            'start_date' => '2025-11-01', 'end_date' => '2025-11-30',
            'total_singular_sessions' => 12,
            'total_plural_sessions' => 30,
            'gross_salary' => 744000, 'deductions' => 6000, 'net_salary' => 738000,
            'status' => 'approved',
        ]);

        EmployeePayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'employee_id' => $this->employee->id,
            'month' => 11, 'year' => 2025,
            'base_salary' => 4000000, 'total_commissions' => 500000,
            'total_deductions' => 100000, 'net_pay' => 4400000,
            'status' => 'approved',
        ]);

        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => $course->id,
            'branch_id' => $this->branch->id,
            'start_date' => '2025-11-01',
            'paid' => 0, 'total_price' => 1000000,
        ]);

        $this->lessonPlan = LessonPlan::create([
            'teacher_id' => $this->teacher->id, 'plan_date' => '2025-11-01',
        ]);

        foreach (self::SESSION_DATES as $date) {
            StudentSessionReservation::create([
                'lesson_plan_id' => $this->lessonPlan->id,
                'student_course_id' => $this->enrolment->id,
                'session_date' => $date.' 09:00:00',
                'session_type' => SessionType::ON_SITE->value,
                'attended' => AttendanceStatus::ATTENDED->value,
            ]);
        }

        // A second branch, so branch fencing is testable rather than assumed.
        $otherBranch = Branch::factory()->create();
        $this->otherTeacher = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => $otherBranch->id,
                'user_id' => User::factory()->create()->id,
            ])->id,
        ]);
        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $otherBranch->id,
            'teacher_id' => $this->otherTeacher->id,
            'month' => 11, 'year' => 2025,
            'start_date' => '2025-11-01', 'end_date' => '2025-11-30',
            'total_singular_sessions' => 1, 'total_plural_sessions' => 1,
            'gross_salary' => 1, 'deductions' => 0, 'net_salary' => 1,
            'status' => 'approved',
        ]);
    }

    /**
     * Money and hours are compared NUMERICALLY, never through assertJsonPath.
     *
     * assertJsonPath compares with assertSame, and json_encode(744000.0) emits `744000`,
     * which decodes as an int — so a float literal can never match, and an int literal
     * only matches for as long as the figure happens to be whole. Comparing with a delta
     * makes the assertion about the NUMBER rather than about PHP's JSON rendering of it.
     *
     * @param  array<string, float>  $expected  json path => expected figure
     */
    private function assertNumbers(TestResponse $response, array $expected): void
    {
        foreach ($expected as $path => $value) {
            $actual = $response->json($path);

            $this->assertIsNumeric($actual, "Expected a number at '{$path}', got: ".var_export($actual, true));
            $this->assertEqualsWithDelta($value, (float) $actual, 0.01, "Wrong figure at '{$path}'.");
        }
    }

    public function test_gross_is_sessions_times_their_own_prices(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
            ->assertOk()
            ->assertJsonPath('message', 'Payroll summary retrieved successfully.')
            ->assertJsonPath('data.period', 'Nov-2025')
            ->assertJsonPath('data.role', 'Teacher')
            ->assertJsonPath('data.items.0.teacherName', 'Ahmad Ali')
            ->assertJsonPath('data.items.0.currency', 'SYP');

        $this->assertNumbers($response, [
            'data.items.0.grossTotal' => 744000,
            'data.items.0.deductions' => 6000,
            'data.items.0.netSalary' => 738000,
        ]);
    }

    /** The owner-requested breakdown of spec §3 — beyond the contract, deliberately. */
    public function test_the_session_breakdown_is_returned_with_counts_and_unit_prices(): void
    {
        Sanctum::actingAs($this->user);

        $this->assertNumbers($this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher'), [
            'data.items.0.sessions.singular.count' => 12,
            'data.items.0.sessions.singular.unitPrice' => 12000,
            'data.items.0.sessions.singular.total' => 144000,
            'data.items.0.sessions.dual.count' => 30,
            'data.items.0.sessions.dual.unitPrice' => 20000,
            'data.items.0.sessions.dual.total' => 600000,
        ]);
    }

    public function test_hours_come_from_the_language_session_duration(): void
    {
        Sanctum::actingAs($this->user);

        $this->assertNumbers($this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher'), [
            'data.items.0.totalHours' => 4,
            'data.items.0.hourRate' => 186000,
        ]);
    }

    /** hourRate is derived, so it MUST reconcile. This is the assertion that catches drift. */
    public function test_hour_rate_times_hours_reconciles_to_gross(): void
    {
        Sanctum::actingAs($this->user);

        $item = $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
            ->json('data.items.0');

        $this->assertEqualsWithDelta(
            (float) $item['grossTotal'],
            (float) $item['hourRate'] * (float) $item['totalHours'],
            0.01
        );
    }

    /** A language with no duration row is a configuration gap, not a payroll failure. */
    public function test_a_language_without_a_duration_contributes_zero_hours_and_does_not_500(): void
    {
        LanguageSessionDuration::where('language_id', $this->english->id)->delete();

        Sanctum::actingAs($this->user);

        $this->assertNumbers($this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')->assertOk(), [
            'data.items.0.totalHours' => 0,
            'data.items.0.hourRate' => 0,
            // Pay is unaffected: sessions, not hours, are what pay.
            'data.items.0.grossTotal' => 744000,
        ]);
    }

    /** Only ATTENDED sessions add minutes. A booking is not work. */
    public function test_scheduled_but_unattended_sessions_do_not_add_hours(): void
    {
        StudentSessionReservation::create([
            'lesson_plan_id' => $this->lessonPlan->id,
            'student_course_id' => $this->enrolment->id,
            'session_date' => '2025-11-20 09:00:00',
            'session_type' => SessionType::ON_SITE->value,
            'attended' => AttendanceStatus::SCHEDULED->value,
        ]);

        Sanctum::actingAs($this->user);

        // Unchanged: the booking added a day to the logs, but no minutes.
        $this->assertNumbers($this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher'), [
            'data.items.0.totalHours' => 4,
        ]);
    }

    /**
     * Spec §3: a date that had a session which was never held is kept as a zero row —
     * the contract's own dailyLogs example carries one — while a date with nothing at
     * all is dropped.
     */
    public function test_a_day_with_only_an_unattended_session_is_a_zero_row_in_the_daily_logs(): void
    {
        StudentSessionReservation::create([
            'lesson_plan_id' => $this->lessonPlan->id,
            'student_course_id' => $this->enrolment->id,
            'session_date' => '2025-11-20 09:00:00',
            'session_type' => SessionType::ON_SITE->value,
            'attended' => AttendanceStatus::SCHEDULED->value,
        ]);

        Sanctum::actingAs($this->user);

        $logs = $this->getJson("/api/getPayrollDetails/{$this->teacher->id}?month=Nov-2025")
            ->assertOk()
            ->json('data.dailyLogs');

        $this->assertCount(5, $logs);
        $this->assertSame('2025-11-20', $logs[4]['date']);
        $this->assertEqualsWithDelta(0, (float) $logs[4]['hours'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $logs[4]['dailyTotal'], 0.01);
    }

    /** The visibility lock PayrollService already enforces, preserved (spec §5.1). */
    public function test_draft_rows_are_never_returned(): void
    {
        TeacherPayroll::withoutGlobalScopes()
            ->where('teacher_id', $this->teacher->id)
            ->update(['status' => 'draft']);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    public function test_totals_sum_the_whole_filtered_set_not_just_the_page(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
            ->assertJsonPath('data.totals.currency', 'SYP');

        $this->assertNumbers($response, [
            'data.totals.grossTotal' => 744000,
            'data.totals.totalHours' => 4,
            'data.totals.netSalary' => 738000,
            'data.pagination.totalItems' => 1,
            'data.pagination.pageSize' => 10,
        ]);
    }

    /** Another branch's teacher is not in this branch's list at all. */
    public function test_the_list_is_fenced_to_the_callers_branch(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.teacherId', $this->teacher->id);
    }

    public function test_the_role_filter_reads_the_employee_table(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/getPayroll?month=Nov-2025&role=Employee')
            ->assertOk()
            ->assertJsonPath('data.role', 'Employee')
            ->assertJsonPath('data.items.0.employeeName', 'Rana Haddad')
            // Staff are salaried: no session block at all.
            ->assertJsonPath('data.items.0.sessions', null);

        $this->assertNumbers($response, [
            // base_salary + total_commissions
            'data.items.0.grossTotal' => 4500000,
            'data.items.0.netSalary' => 4400000,
        ]);
    }

    public function test_an_unknown_role_is_refused_by_validation(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getPayroll?month=Nov-2025&role=Janitor')->assertStatus(422);
    }

    /** The example sends NOV-2025 uppercase where the list sends Nov-2025 (spec §5.1). */
    public function test_the_month_parameter_is_case_insensitive(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson("/api/getPayrollDetails/{$this->teacher->id}?month=NOV-2025")
            ->assertOk()
            ->assertJsonPath('data.period', 'NOV 2025');   // space, not hyphen, per the example
    }

    public function test_details_returns_one_daily_log_per_day_with_a_session(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson("/api/getPayrollDetails/{$this->teacher->id}?month=Nov-2025")
            ->assertOk();

        $this->assertNumbers($response, [
            'data.totalHours' => 4,
            'data.hourRate' => 186000,
            'data.grossTotal' => 744000,
            'data.dailyLogs.0.hours' => 1,
            'data.dailyLogs.0.dailyTotal' => 186000,
        ]);

        $logs = $response->json('data.dailyLogs');

        $this->assertCount(4, $logs);
        $this->assertSame('2025-11-01', $logs[0]['date']);
        $this->assertSame('Saturday', $logs[0]['day']);
        $this->assertSame('SYP', $logs[0]['currency']);
    }

    /** Each daily total is one hour of the derived rate; the four sum to gross. */
    public function test_the_daily_logs_sum_to_the_gross(): void
    {
        Sanctum::actingAs($this->user);

        $data = $this->getJson("/api/getPayrollDetails/{$this->teacher->id}?month=Nov-2025")
            ->json('data');

        $this->assertEqualsWithDelta(
            (float) $data['grossTotal'],
            (float) array_sum(array_column($data['dailyLogs'], 'dailyTotal')),
            0.01
        );
    }

    public function test_another_branchs_payroll_is_not_returned(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson("/api/getPayrollDetails/{$this->otherTeacher->id}?month=Nov-2025")
            ->assertStatus(404);
    }

    public function test_approve_delegates_to_the_accountant_ladder(): void
    {
        $period = PayrollPeriod::create([
            'branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026,
            'approval_status' => PayrollApprovalStatus::PENDING_APPROVAL->value,
            'submitted_by' => $this->employee->id, 'submitted_at' => now(),
        ]);

        Sanctum::actingAs($this->user);

        $this->postJson("/api/approvePayrollReport/{$period->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Payroll report for August 2026 approved successfully.')
            ->assertJsonPath('data.month', 8)
            ->assertJsonPath('data.year', 2026)
            ->assertJsonPath('data.status', 'Approved');

        $this->assertDatabaseHas('payroll_periods', [
            'id' => $period->id,
            // PAYROLL_APPROVED, not APPROVED: the plan named a case that does not exist.
            'approval_status' => PayrollApprovalStatus::PAYROLL_APPROVED->value,
            'approved_by' => $this->employee->id,
        ]);
    }

    public function test_confirm_funds_delegates_to_the_accountant_ladder(): void
    {
        $period = PayrollPeriod::create([
            'branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026,
            // FUNDS_SENT_NOTIFICATION is the rung confirmFunds() moves off, per the
            // ladder in AccountantPayrollService::PERIOD_LADDER.
            'approval_status' => PayrollApprovalStatus::FUNDS_SENT_NOTIFICATION->value,
            'transferred_amount_syp_new' => 500000, 'funds_sent_at' => now(),
        ]);

        Sanctum::actingAs($this->user);

        $this->postJson("/api/confirmPayrollFund/{$period->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Payroll fund confirmed successfully.')
            ->assertJsonPath('data.reportId', $period->id)
            ->assertJsonPath('data.status', 'Fund Confirmed');

        $this->assertDatabaseHas('payroll_periods', [
            'id' => $period->id,
            'approval_status' => PayrollApprovalStatus::FUNDS_RECEIVED->value,
            'funds_confirmed_by' => $this->employee->id,
        ]);
    }

    /**
     * Off the ladder. 409, not the 422 the plan predicted: the refusal comes from
     * AccountantPayrollService, which raises AccountantApiException::conflict(), and
     * that service is not ours to change.
     */
    public function test_approving_a_period_off_the_ladder_is_refused(): void
    {
        $draft = PayrollPeriod::create([
            'branch_id' => $this->branch->id, 'month' => 9, 'year' => 2026,
            'approval_status' => PayrollApprovalStatus::DRAFT->value,
        ]);

        Sanctum::actingAs($this->user);

        $this->postJson("/api/approvePayrollReport/{$draft->id}")->assertStatus(409);

        $this->assertDatabaseHas('payroll_periods', [
            'id' => $draft->id, 'approval_status' => PayrollApprovalStatus::DRAFT->value,
        ]);
    }

    /** A period at another branch is not found, so nothing is written. */
    public function test_approving_another_branchs_period_is_not_found(): void
    {
        $period = PayrollPeriod::create([
            'branch_id' => Branch::factory()->create()->id, 'month' => 8, 'year' => 2026,
            'approval_status' => PayrollApprovalStatus::PENDING_APPROVAL->value,
        ]);

        Sanctum::actingAs($this->user);

        $this->postJson("/api/approvePayrollReport/{$period->id}")->assertStatus(404);

        $this->assertDatabaseHas('payroll_periods', [
            'id' => $period->id,
            'approval_status' => PayrollApprovalStatus::PENDING_APPROVAL->value,
        ]);
    }
}
