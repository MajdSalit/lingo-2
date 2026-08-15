<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\LessonPlan;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentBlacklist;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AttendanceGateTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    private function reservation(): StudentSessionReservation
    {
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);
        // lesson_plans holds exactly (teacher_id, plan_date): it has no branch_id and no
        // session_date column, so the brief's payload for this row could never insert.
        $plan = LessonPlan::create([
            'teacher_id' => $teacher->id,
            'plan_date' => now()->toDateString(),
        ]);

        return StudentSessionReservation::create([
            'lesson_plan_id' => $plan->id, 'student_course_id' => $this->enrolment->id,
            'session_date' => now()->toDateTimeString(),
            'session_type' => SessionType::ON_SITE->value,
            'attended' => AttendanceStatus::SCHEDULED->value,
        ]);
    }

    private function statusOf(StudentSessionReservation $reservation): string
    {
        $attended = $reservation->fresh()->attended;

        return $attended instanceof \BackedEnum ? $attended->value : $attended;
    }

    public function test_a_paid_up_student_is_admitted_and_marked_attended(): void
    {
        $this->enrolment->update(['paid' => 1000000]);
        $reservation = $this->reservation();

        $result = $this->service()->recordAttendance($reservation->id, $this->branch->id);

        $this->assertTrue($result['is_allowed']);
        $this->assertSame(AttendanceStatus::ATTENDED->value, $result['attendance_status']);
        $this->assertSame(AttendanceStatus::ATTENDED->value, $this->statusOf($reservation));
        $this->assertSame(1, (int) $this->enrolment->fresh()->total_attended_sessions);
    }

    public function test_a_student_in_arrears_past_the_due_date_is_blocked(): void
    {
        $this->enrolment->update(['paid' => 0, 'due_date' => now()->subDay()->toDateString()]);
        $reservation = $this->reservation();

        $result = $this->service()->recordAttendance($reservation->id, $this->branch->id);

        $this->assertFalse($result['is_allowed']);
        $this->assertSame('blocked_unpaid', $result['attendance_status']);
        $this->assertSame(1000000.0, $result['remaining_balance_syp_new']);

        // The session must not be marked attended when entry was refused.
        $this->assertSame(AttendanceStatus::SCHEDULED->value, $this->statusOf($reservation));
        $this->assertSame(0, (int) $this->enrolment->fresh()->total_attended_sessions);
    }

    public function test_arrears_before_the_due_date_do_not_block(): void
    {
        // Owing money is normal mid-course; only a missed due date blocks entry.
        $this->enrolment->update(['paid' => 0, 'due_date' => now()->addWeek()->toDateString()]);

        $this->assertTrue($this->service()->recordAttendance($this->reservation()->id, $this->branch->id)['is_allowed']);
    }

    public function test_the_due_date_itself_does_not_block(): void
    {
        // The money is due by the END of the due date. Blocking during that day would
        // turn the agreed deadline into the day before it.
        $this->enrolment->update(['paid' => 0, 'due_date' => now()->toDateString()]);

        $this->assertTrue($this->service()->recordAttendance($this->reservation()->id, $this->branch->id)['is_allowed']);
    }

    public function test_a_null_due_date_never_blocks(): void
    {
        $this->enrolment->update(['paid' => 0, 'due_date' => null]);

        $this->assertTrue($this->service()->recordAttendance($this->reservation()->id, $this->branch->id)['is_allowed']);
    }

    public function test_an_unsettled_fine_alone_blocks_a_student_whose_fee_is_paid(): void
    {
        // Since fines became first-class, total_price is the COURSE FEE alone. A gate
        // reading total_price - paid sees nothing owed here and waves the student in
        // while the fine sits unpaid on student_fines.
        $this->enrolment->update(['paid' => 1000000, 'due_date' => now()->subDay()->toDateString()]);

        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'student_course_id' => $this->enrolment->id,
            'amount' => 50000, 'paid_amount' => 0,
            'reason' => 'Late cancellation', 'issued_by' => $this->employee->id,
        ]);

        $result = $this->service()->recordAttendance($this->reservation()->id, $this->branch->id);

        $this->assertFalse($result['is_allowed']);
        $this->assertSame('blocked_unpaid', $result['attendance_status']);
        $this->assertSame(50000.0, $result['remaining_balance_syp_new']);
    }

    public function test_a_settled_fine_does_not_block(): void
    {
        $this->enrolment->update(['paid' => 1000000, 'due_date' => now()->subDay()->toDateString()]);

        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'student_course_id' => $this->enrolment->id,
            'amount' => 50000, 'paid_amount' => 50000,
            'reason' => 'Late cancellation, since settled', 'issued_by' => $this->employee->id,
        ]);

        $result = $this->service()->recordAttendance($this->reservation()->id, $this->branch->id);

        $this->assertTrue($result['is_allowed']);
        $this->assertSame(0.0, $result['remaining_balance_syp_new']);
    }

    public function test_a_blacklisted_student_is_blocked_regardless_of_balance(): void
    {
        $this->enrolment->update(['paid' => 1000000]);
        StudentBlacklist::create([
            'student_id' => $this->student->id, 'admin_id' => $this->employee->id,
            'reason' => 'Repeated misconduct',
        ]);

        $result = $this->service()->recordAttendance($this->reservation()->id, $this->branch->id);

        $this->assertFalse($result['is_allowed']);
        $this->assertSame('blocked_blacklisted', $result['attendance_status']);
    }

    public function test_blacklisting_outranks_arrears_so_the_message_names_the_real_reason(): void
    {
        $this->enrolment->update(['paid' => 0, 'due_date' => now()->subDay()->toDateString()]);
        StudentBlacklist::create([
            'student_id' => $this->student->id, 'admin_id' => $this->employee->id,
            'reason' => 'Repeated misconduct',
        ]);

        $result = $this->service()->recordAttendance($this->reservation()->id, $this->branch->id);

        $this->assertSame('blocked_blacklisted', $result['attendance_status']);
    }

    public function test_marking_the_same_session_twice_counts_one_attendance(): void
    {
        $this->enrolment->update(['paid' => 1000000]);
        $reservation = $this->reservation();

        $this->service()->recordAttendance($reservation->id, $this->branch->id);
        $this->service()->recordAttendance($reservation->id, $this->branch->id);

        $this->assertSame(1, (int) $this->enrolment->fresh()->total_attended_sessions);
    }

    public function test_a_session_from_another_branch_is_refused(): void
    {
        $reservation = $this->reservation();

        $this->expectException(ValidationException::class);

        $this->service()->recordAttendance($reservation->id, Branch::factory()->create()->id);
    }
}
