<?php

namespace Tests\Feature\Student;

use App\Enums\AttendanceStatus;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\InstituteFinancialPolicy;
use App\Models\LessonPlan;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Task 6b part 5: a student carrying an outstanding balance may hold only the branch's
 * allowance of upcoming sessions.
 *
 * Every "allowed" case here matters as much as the refusal: this guard sits on a live,
 * already-shipped endpoint, so a rule that over-blocks stops a branch taking bookings.
 */
class UnpaidReservationBlockTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Student $student;

    private Branch $branch;

    private Course $course;

    private Teacher $teacher;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);
        $this->branch = Branch::factory()->create();
        $this->course = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        TeacherCourse::withoutGlobalScopes()->create([
            'teacher_id' => $this->teacher->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id,
        ]);

        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function policy(bool $block = true, int $allowance = 2): void
    {
        InstituteFinancialPolicy::withoutGlobalScope('branch')->create([
            'branch_id' => $this->branch->id,
            'block_unpaid_reservations' => $block,
            'unpaid_session_allowance' => $allowance,
        ]);
    }

    /** Books through the live endpoint so the guard is exercised where it really sits. */
    private function book(int $daysAhead, string $time = '10:00')
    {
        return $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => now()->addDays($daysAhead)->toDateString(),
            'time' => $time, 'session_type' => 'virtual',
        ]);
    }

    private function reservation(string $when, AttendanceStatus $status): void
    {
        $plan = LessonPlan::firstOrCreate([
            'teacher_id' => $this->teacher->id, 'plan_date' => substr($when, 0, 10),
        ]);

        StudentSessionReservation::create([
            'lesson_plan_id' => $plan->id, 'student_course_id' => $this->enrolment->id,
            'session_date' => $when, 'dual_session' => false, 'is_fixed' => false,
            'session_type' => 'virtual', 'attended' => $status, 'session_content' => null,
        ]);
    }

    public function test_booking_is_refused_once_the_allowance_is_reached_while_a_balance_is_owed(): void
    {
        $this->policy(allowance: 2);

        $this->book(1)->assertStatus(201);
        $this->book(2)->assertStatus(201);

        $this->book(3)
            ->assertStatus(422)
            ->assertJsonValidationErrors('enrolment');

        // The refusal is a refusal: nothing was written.
        $this->assertDatabaseCount('student_session_reservations', 2);
    }

    public function test_booking_below_the_allowance_is_allowed(): void
    {
        $this->policy(allowance: 4);

        $this->book(1)->assertStatus(201);
        $this->book(2)->assertStatus(201);
        $this->book(3)->assertStatus(201);

        $this->assertDatabaseCount('student_session_reservations', 3);
    }

    public function test_a_branch_with_no_policy_row_still_takes_bookings(): void
    {
        // No policy at all. Absence of policy is not a block — this is the case every
        // pre-existing Student test lands in.
        $this->reservation(now()->addDays(1)->toDateTimeString(), AttendanceStatus::SCHEDULED);
        $this->reservation(now()->addDays(2)->toDateTimeString(), AttendanceStatus::SCHEDULED);

        $this->book(3)->assertStatus(201);
    }

    public function test_a_branch_that_switched_the_block_off_still_takes_bookings(): void
    {
        $this->policy(block: false, allowance: 0);

        $this->book(1)->assertStatus(201);
    }

    public function test_a_settled_student_books_freely_whatever_the_allowance(): void
    {
        $this->policy(allowance: 0);
        $this->enrolment->update(['paid' => 1000]);

        $this->book(1)->assertStatus(201);
        $this->book(2)->assertStatus(201);
    }

    public function test_an_unsettled_fine_alone_is_enough_to_block(): void
    {
        $this->policy(allowance: 1);
        // Course fee fully settled — the fine is the only thing outstanding.
        $this->enrolment->update(['paid' => 1000]);

        $this->book(1)->assertStatus(201);

        StudentFine::withoutGlobalScope('branch')->create([
            'branch_id' => $this->branch->id, 'student_course_id' => $this->enrolment->id,
            'amount' => 500, 'paid_amount' => 0, 'reason' => 'Late book return',
            'issued_by' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        $this->book(2)
            ->assertStatus(422)
            ->assertJsonValidationErrors('enrolment');
    }

    public function test_a_settled_fine_does_not_block(): void
    {
        $this->policy(allowance: 1);
        $this->enrolment->update(['paid' => 1000]);

        StudentFine::withoutGlobalScope('branch')->create([
            'branch_id' => $this->branch->id, 'student_course_id' => $this->enrolment->id,
            'amount' => 500, 'paid_amount' => 500, 'reason' => 'Late book return',
            'issued_by' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        $this->book(1)->assertStatus(201);
        $this->book(2)->assertStatus(201);
    }

    /**
     * The restriction is self-clearing by design: it counts only what is still ahead of
     * the student, so sessions they have already sat never accumulate against them.
     */
    public function test_past_and_non_scheduled_sessions_do_not_count_against_the_allowance(): void
    {
        $this->policy(allowance: 1);

        $this->reservation(now()->subDays(5)->toDateTimeString(), AttendanceStatus::ATTENDED);
        $this->reservation(now()->subDays(3)->toDateTimeString(), AttendanceStatus::SCHEDULED);
        $this->reservation(now()->addDays(4)->toDateTimeString(), AttendanceStatus::CANCELLED);

        $this->book(1)->assertStatus(201);
    }

    public function test_paying_the_balance_lifts_the_block(): void
    {
        $this->policy(allowance: 1);

        $this->book(1)->assertStatus(201);
        $this->book(2)->assertStatus(422);

        $this->enrolment->update(['paid' => 1000]);

        $this->book(2)->assertStatus(201);
    }

    /**
     * student_course has no unique index on (student_id, course_id) and re-enrolment is
     * expected, so bookSession() must pick the LIVE enrolment. Selecting on the bare pair
     * returned the lowest id — a withdrawn, fully settled row — and the guard, reading
     * that row, saw nothing outstanding and waved every booking through. The reservations
     * were attached to the dead enrolment too, which would carry into attendance.
     */
    public function test_a_re_enrolled_student_books_against_the_live_enrolment(): void
    {
        $this->policy(allowance: 1);

        // The setUp row becomes the history: withdrawn last month, fully settled.
        $this->enrolment->update(['paid' => 1000, 'withdrawn_at' => now()->subMonth()]);

        $live = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000,
        ]);

        $this->book(1)->assertStatus(201);

        // The allowance is 1 and the live enrolment owes 1000, so the second booking is
        // refused. Against the withdrawn row it was allowed, indefinitely.
        $this->book(2)
            ->assertStatus(422)
            ->assertJsonValidationErrors('enrolment');

        $this->assertDatabaseHas('student_session_reservations', ['student_course_id' => $live->id]);
        $this->assertDatabaseMissing('student_session_reservations', [
            'student_course_id' => $this->enrolment->id,
        ]);
    }
}
