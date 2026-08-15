<?php

namespace Tests\Unit\Decorators;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use App\Http\Resources\Student\EnrolledCourseResource;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Student\StudentCourseServiceInterface;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Proves the cross-service cache invalidation the Accountant decorator now performs:
 * marking attendance (or withdrawing) through StudentFinanceServiceInterface must
 * orphan the Student side's cached course lists, because both write paths mutate
 * columns EnrolledCourseResource / getMyCourses() / getCompletedCourses() read.
 *
 * CACHE_DRIVER=array in phpunit.xml is a real store that persists for the life of one
 * test method, so a warm-then-invalidate sequence within a single test is genuine —
 * not a mock recording an expectation.
 */
class CachedStudentFinanceServiceTest extends TestCase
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
        $course = Course::factory()->create(['branch_id' => $this->branch->id, 'session_count' => 10]);
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 1000000, 'total_price' => 1000000, 'total_attended_sessions' => 0,
        ]);
    }

    private function reservation(): StudentSessionReservation
    {
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);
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

    private function progressFor(StudentCourse $enrolment): float
    {
        return (new EnrolledCourseResource($enrolment))->toArray(new Request)['progress'];
    }

    public function test_marking_attendance_through_the_accountant_service_invalidates_the_students_cached_courses(): void
    {
        $courseService = app(StudentCourseServiceInterface::class);
        $financeService = app(StudentFinanceServiceInterface::class);
        $reservation = $this->reservation();

        // Warm the Student-side cache: progress reads 0 attended sessions of 10.
        $cached = $courseService->getMyCourses($this->student->id)->firstWhere('id', $this->enrolment->id);
        $this->assertSame(0.0, $this->progressFor($cached));

        // Mark attendance through the Accountant service — this is the write the review
        // finding says nothing cached reads. It increments total_attended_sessions.
        $result = $financeService->recordAttendance($reservation->id, $this->branch->id);
        $this->assertTrue($result['is_allowed']);

        // Read the student's courses again. Without the cross-boundary bump this would
        // still be the stale cached collection with progress 0.0.
        $after = $courseService->getMyCourses($this->student->id)->firstWhere('id', $this->enrolment->id);
        $this->assertSame(0.1, $this->progressFor($after));
    }

    public function test_withdrawing_through_the_accountant_service_invalidates_the_students_cached_courses(): void
    {
        $courseService = app(StudentCourseServiceInterface::class);
        $financeService = app(StudentFinanceServiceInterface::class);

        // Warm the Student-side cache: the enrolment is still active.
        $cached = $courseService->getMyCourses($this->student->id);
        $this->assertTrue($cached->contains('id', $this->enrolment->id));

        $financeService->withdraw($this->student->id, ['withdrawal_reason' => 'Relocated']);

        // Without the cross-boundary bump, the withdrawn enrolment would still show up
        // under "my courses" from the stale cached collection.
        $after = $courseService->getMyCourses($this->student->id);
        $this->assertFalse($after->contains('id', $this->enrolment->id));
    }
}
