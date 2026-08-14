<?php

namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\TeacherWorkHourSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SessionEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Student $student;

    private Branch $branch;

    private Course $course;

    private Teacher $teacher;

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

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000,
        ]);

        Sanctum::actingAs($this->user);
    }

    public function test_instructors_are_listed_for_a_course(): void
    {
        $this->getJson('/api/v1/session-instructors?course_id='.$this->course->id)
            ->assertOk()
            ->assertJsonPath('data.course_id', $this->course->id)
            ->assertJsonCount(1, 'data.instructors')
            ->assertJsonPath('data.instructors.0.id', $this->teacher->id);
    }

    public function test_the_schedule_lists_free_slots_and_blocked_dates(): void
    {
        TeacherWorkHourSchedule::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'day' => now()->addDay()->format('l'),
            'start_hour' => '08:00:00', 'end_hour' => '10:00:00',
        ]);

        $this->getJson('/api/v1/instructor-schedule?instructor_id='.$this->teacher->id)
            ->assertOk()
            ->assertJsonStructure(['data' => ['instructor_id', 'instructor_name',
                'available_slots', 'unavailable_dates']])
            ->assertJsonPath('data.available_slots.0.times', ['08:00', '09:00']);
    }

    public function test_booking_a_session_persists_it_and_returns_the_booking(): void
    {
        $date = now()->addDays(2)->toDateString();

        $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => $date, 'time' => '10:00', 'session_type' => 'virtual',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.booking.status', 'upcoming')
            ->assertJsonPath('data.booking.type', 'virtual');

        $this->assertDatabaseHas('lesson_plans', ['teacher_id' => $this->teacher->id]);
        $this->assertDatabaseCount('student_session_reservations', 1);
    }

    public function test_booking_rejects_a_session_type_the_column_cannot_store(): void
    {
        // The CDC's "physical" is not the column's spelling ('on-site').
        $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => now()->addDay()->toDateString(), 'time' => '10:00',
            'session_type' => 'physical',
        ])->assertStatus(422);
    }

    public function test_booked_sessions_come_back_nested_under_sessions(): void
    {
        $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => now()->addDays(3)->toDateString(), 'time' => '09:00',
            'session_type' => 'on-site',
        ])->assertStatus(201);

        $this->getJson('/api/v1/booked-sessions')
            ->assertOk()
            ->assertJsonCount(1, 'data.sessions')
            ->assertJsonStructure(['data' => ['sessions' => [['id', 'title', 'instructor', 'date',
                'time', 'type', 'status', 'location', 'zoom_link']]]]);
    }
}
