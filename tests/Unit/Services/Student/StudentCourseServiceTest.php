<?php

namespace Tests\Unit\Services\Student;

use App\Enums\SessionRenewRequestStatus;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Services\Student\StudentCourseService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentCourseServiceTest extends TestCase
{
    use RefreshDatabase;

    private function enrol(Student $student, bool $ended): StudentCourse
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);

        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
            'start_date' => now()->toDateString(), 'ended' => $ended,
            'paid' => 0, 'total_price' => 1000, 'total_attended_sessions' => $ended ? 28 : 7,
        ]);
    }

    public function test_my_courses_excludes_finished_enrolments(): void
    {
        $student = Student::factory()->create();
        $this->enrol($student, false);
        $this->enrol($student, true);

        $this->assertCount(1, (new StudentCourseService)->getMyCourses($student->id));
    }

    public function test_completed_courses_returns_only_finished_enrolments(): void
    {
        $student = Student::factory()->create();
        $this->enrol($student, false);
        $this->enrol($student, true);

        $this->assertCount(1, (new StudentCourseService)->getCompletedCourses($student->id));
    }

    public function test_one_students_enrolments_are_invisible_to_another(): void
    {
        $mine = Student::factory()->create();
        $other = Student::factory()->create();
        $this->enrol($other, false);

        $this->assertCount(0, (new StudentCourseService)->getMyCourses($mine->id));
    }

    public function test_enrolling_creates_the_pivot_row_with_the_courses_branch(): void
    {
        $student = Student::factory()->create();
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);

        $enrolment = (new StudentCourseService)->enrol($student->id, $course->id);

        $this->assertSame($branch->id, $enrolment->branch_id);
        $this->assertFalse((bool) $enrolment->ended);
        $this->assertDatabaseHas('student_course', [
            'student_id' => $student->id, 'course_id' => $course->id,
        ]);
    }

    public function test_enrolling_twice_returns_the_existing_row_rather_than_duplicating(): void
    {
        $student = Student::factory()->create();
        $course = Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $service = new StudentCourseService;
        $first = $service->enrol($student->id, $course->id);
        $second = $service->enrol($student->id, $course->id);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StudentCourse::withoutGlobalScopes()
            ->where('student_id', $student->id)->count());
    }

    public function test_renewal_is_recorded_against_the_enrolment(): void
    {
        $student = Student::factory()->create();
        $enrolment = $this->enrol($student, false);

        $request = (new StudentCourseService)->requestRenewal($student->id, $enrolment->course_id);

        $this->assertSame($enrolment->id, $request->student_course_id);
        $this->assertSame($enrolment->branch_id, $request->branch_id);
        // The admin decides how many sessions the renewal buys and what it costs, so
        // the student's request carries neither and waits.
        $this->assertNull($request->renewal_sessions_count);
        $this->assertNull($request->price);
        $this->assertSame(SessionRenewRequestStatus::PENDING, $request->status);
    }

    public function test_details_for_a_course_the_student_is_not_enrolled_in_throws(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $student = Student::factory()->create();
        $course = Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        (new StudentCourseService)->getCourseDetails($student->id, $course->id);
    }
}
