<?php

namespace Tests\Unit\Services\Student;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LessonPlan;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\TeacherWorkHourSchedule;
use App\Services\Student\StudentSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentSessionServiceTest extends TestCase
{
    use RefreshDatabase;

    private function teacherAt(Branch $branch): Teacher
    {
        return Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $branch->id])->id,
        ]);
    }

    public function test_instructors_are_listed_from_the_teacher_course_pivot(): void
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);
        $teacher = $this->teacherAt($branch);

        TeacherCourse::withoutGlobalScopes()->create([
            'teacher_id' => $teacher->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
        ]);

        $instructors = (new StudentSessionService)->getCourseInstructors($course->id);

        $this->assertCount(1, $instructors);
        $this->assertSame($teacher->id, $instructors->first()->teacher_id);
    }

    public function test_available_slots_are_generated_only_on_the_teachers_working_days(): void
    {
        $branch = Branch::factory()->create();
        $teacher = $this->teacherAt($branch);

        TeacherWorkHourSchedule::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'teacher_id' => $teacher->id,
            'day' => 'Monday', 'start_hour' => '08:00:00', 'end_hour' => '11:00:00',
        ]);

        $schedule = (new StudentSessionService)->getInstructorSchedule($teacher->id, $branch->id);

        $this->assertNotEmpty($schedule['available_slots']);
        foreach ($schedule['available_slots'] as $slot) {
            $this->assertSame('Monday', date('l', strtotime($slot['date'])));
            // 08:00, 09:00, 10:00 — the end hour is exclusive.
            $this->assertSame(['08:00', '09:00', '10:00'], $slot['times']);
        }
    }

    public function test_institute_wide_holidays_appear_in_unavailable_dates(): void
    {
        $branch = Branch::factory()->create();
        $teacher = $this->teacherAt($branch);
        $date = now()->addDays(3)->toDateString();

        // branch_id null: the global scope's `where branch_id = X` would hide this row.
        Holiday::withoutGlobalScopes()->create([
            'branch_id' => null, 'holiday_name' => 'National Day',
            'start_date' => $date, 'end_date' => $date,
        ]);

        $schedule = (new StudentSessionService)->getInstructorSchedule($teacher->id, $branch->id);

        $this->assertContains($date, $schedule['unavailable_dates']);
    }

    public function test_booking_creates_the_reservation_and_reuses_the_days_lesson_plan(): void
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);
        $student = Student::factory()->create();
        $teacher = $this->teacherAt($branch);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 1000,
        ]);

        $service = new StudentSessionService;
        $payload = [
            'course_id' => $course->id, 'instructor_id' => $teacher->id,
            'date' => now()->addDays(2)->toDateString(), 'time' => '10:00',
            'session_type' => 'virtual',
        ];

        $first = $service->bookSession($student->id, $payload);
        $second = $service->bookSession($student->id, array_merge($payload, ['time' => '11:00']));

        $this->assertSame(SessionType::VIRTUAL, $first->session_type);
        // A brand-new booking has not happened yet — it must not be an absence.
        $this->assertSame(AttendanceStatus::SCHEDULED, $first->attended);
        // One plan per (teacher, date) — the second booking must not create another.
        $this->assertSame($first->lesson_plan_id, $second->lesson_plan_id);
        $this->assertSame(1, LessonPlan::count());
    }

    public function test_booked_sessions_are_limited_to_the_students_own_enrolments(): void
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);
        $mine = Student::factory()->create();
        $other = Student::factory()->create();
        $teacher = $this->teacherAt($branch);

        foreach ([$mine, $other] as $student) {
            StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $student->id, 'course_id' => $course->id,
                'branch_id' => $branch->id, 'start_date' => now()->toDateString(),
                'paid' => 0, 'total_price' => 1000,
            ]);
        }

        $service = new StudentSessionService;
        $service->bookSession($other->id, [
            'course_id' => $course->id, 'instructor_id' => $teacher->id,
            'date' => now()->addDay()->toDateString(), 'time' => '09:00',
            'session_type' => 'virtual',
        ]);

        $this->assertCount(0, $service->getBookedSessions($mine->id));
        $this->assertCount(1, $service->getBookedSessions($other->id));
    }
}
