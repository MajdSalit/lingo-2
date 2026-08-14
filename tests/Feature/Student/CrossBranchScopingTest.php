<?php

namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression cover for the bug end-to-end verification caught.
 *
 * EmployeeSeeder gives every user an employee row — students included — so
 * BelongsToBranch really does fire on a student request and pins reads to that one
 * branch. Calling withoutGlobalScopes() on the outer query is not enough: eager-loaded
 * relations apply the scope independently, so `course` came back null for every
 * enrolment outside the employee's branch.
 */
class CrossBranchScopingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Student $student;

    private Branch $homeBranch;

    private Branch $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->homeBranch = Branch::factory()->create();
        $this->otherBranch = Branch::factory()->create();

        $this->user = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);

        // The condition that broke it: the student's user also has an employee profile,
        // pinned to a branch their enrolments are NOT in.
        Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->homeBranch->id,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function enrolAt(Branch $branch, bool $ended = false): Course
    {
        $course = Course::factory()->create([
            'branch_id' => $branch->id, 'session_count' => 28,
        ]);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $course->id,
            'branch_id' => $branch->id, 'start_date' => now()->toDateString(),
            'ended' => $ended, 'paid' => 0, 'total_price' => 1000,
            'total_attended_sessions' => 14,
        ]);

        return $course;
    }

    public function test_my_courses_resolves_a_course_outside_the_employee_branch(): void
    {
        $course = $this->enrolAt($this->otherBranch);

        $this->getJson('/api/v1/courses/my-courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            // Before the fix every one of these was null.
            ->assertJsonPath('data.0.id', $course->id)
            ->assertJsonPath('data.0.title', $course->course_name)
            ->assertJsonPath('data.0.progress', 0.5);
    }

    public function test_completed_courses_resolves_a_course_outside_the_employee_branch(): void
    {
        $course = $this->enrolAt($this->otherBranch, true);

        $this->getJson('/api/v1/courses-completed')
            ->assertOk()
            ->assertJsonPath('data.courses.0.id', $course->id)
            ->assertJsonPath('data.courses.0.title', $course->course_name);
    }

    public function test_the_instructor_name_resolves_across_branches(): void
    {
        $course = $this->enrolAt($this->otherBranch);

        $teacherUser = User::factory()->create([
            'first_name' => 'Marco', 'middle_name' => '', 'last_name' => 'Rossi',
        ]);
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'user_id' => $teacherUser->id, 'branch_id' => $this->otherBranch->id,
            ])->id,
        ]);
        TeacherCourse::withoutGlobalScopes()->create([
            'teacher_id' => $teacher->id, 'course_id' => $course->id,
            'branch_id' => $this->otherBranch->id,
        ]);

        $this->getJson('/api/v1/courses/my-courses')
            ->assertOk()
            ->assertJsonPath('data.0.instructor', 'Marco Rossi');
    }

    public function test_booked_sessions_resolve_a_course_outside_the_employee_branch(): void
    {
        $course = $this->enrolAt($this->otherBranch);

        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create([
                'branch_id' => $this->otherBranch->id,
            ])->id,
        ]);

        $this->postJson('/api/v1/book-session', [
            'course_id' => $course->id, 'instructor_id' => $teacher->id,
            'date' => now()->addDays(2)->toDateString(), 'time' => '10:00',
            'session_type' => 'virtual',
        ])->assertStatus(201);

        $this->getJson('/api/v1/booked-sessions')
            ->assertOk()
            ->assertJsonPath('data.sessions.0.title', $course->course_name);
    }
}
