<?php

namespace Tests\Unit\Traits;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use App\Traits\ResolvesStudentContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ResolvesStudentContextTest extends TestCase
{
    use RefreshDatabase;

    private object $subject;

    protected function setUp(): void
    {
        parent::setUp();

        // An anonymous class is the cheapest way to exercise a trait in isolation.
        $this->subject = new class
        {
            use ResolvesStudentContext {
                resolveStudent as public;
                resolveStudentBranchId as public;
                notAStudentResponse as public;
                notEnrolledResponse as public;
            }
        };
    }

    private function enrol(Student $student, Branch $branch): void
    {
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id,
            'branch_id' => $branch->id,
            'course_id' => Course::factory()->create(['branch_id' => $branch->id])->id,
            'start_date' => now()->toDateString(),
            'paid' => 0,
            'total_price' => 100,
        ]);
    }

    public function test_returns_null_when_the_user_has_no_student_profile(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => User::factory()->create());

        $this->assertNull($this->subject->resolveStudent($request));
    }

    public function test_resolves_the_student_profile_of_the_authenticated_user(): void
    {
        $user = User::factory()->create();
        $student = Student::factory()->create(['user_id' => $user->id]);

        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        $this->assertSame($student->id, $this->subject->resolveStudent($request)->id);
    }

    public function test_branch_comes_from_the_most_recent_enrolment(): void
    {
        $student = Student::factory()->create();
        $first = Branch::factory()->create();
        $latest = Branch::factory()->create();

        $this->enrol($student, $first);
        $this->enrol($student, $latest);

        $this->assertSame($latest->id, $this->subject->resolveStudentBranchId($student));
    }

    public function test_branch_is_null_for_a_student_with_no_enrolment(): void
    {
        $this->assertNull($this->subject->resolveStudentBranchId(Student::factory()->create()));
    }

    public function test_the_two_refusal_responses_carry_the_documented_codes(): void
    {
        $this->assertSame(403, $this->subject->notAStudentResponse()->getStatusCode());
        $this->assertSame(422, $this->subject->notEnrolledResponse()->getStatusCode());
    }
}
