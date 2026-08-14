<?php

namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\LessonPlan;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\StudentSessionSummary;
use App\Services\Student\StudentToolsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentToolsServiceTest extends TestCase
{
    use RefreshDatabase;

    private function summaryFor(Student $student, string $text): void
    {
        $branch = Branch::factory()->create();
        $enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => $branch->id,
            'course_id' => Course::factory()->create(['branch_id' => $branch->id])->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 100,
        ]);

        $reservation = StudentSessionReservation::create([
            'lesson_plan_id' => LessonPlan::factory()->create()->id,
            'student_course_id' => $enrolment->id, 'session_date' => now()->subDay(),
            'dual_session' => false, 'is_fixed' => true,
            'session_type' => 'virtual', 'attended' => 'attended',
        ]);

        StudentSessionSummary::withoutGlobalScopes()->create([
            'student_session_reservation_id' => $reservation->id,
            'branch_id' => $branch->id, 'summary' => $text,
        ]);
    }

    public function test_summaries_are_returned_for_the_students_own_sessions(): void
    {
        $student = Student::factory()->create();
        $this->summaryFor($student, 'Business English Vocabulary');

        $summaries = (new StudentToolsService)->getClassSummaries($student->id);

        $this->assertCount(1, $summaries);
        $this->assertSame('Business English Vocabulary', $summaries->first()->summary);
    }

    public function test_another_students_summaries_are_not_visible(): void
    {
        $mine = Student::factory()->create();
        $this->summaryFor(Student::factory()->create(), 'Not mine');

        $this->assertCount(0, (new StudentToolsService)->getClassSummaries($mine->id));
    }
}
