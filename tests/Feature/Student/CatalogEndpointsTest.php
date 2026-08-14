<?php

namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Models\OperatingHour;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogEndpointsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Branch, 2: Course} */
    private function enrolledStudent(): array
    {
        $user = User::factory()->create();
        $student = Student::factory()->create(['user_id' => $user->id]);
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 100,
        ]);

        return [$user, $branch, $course];
    }

    public function test_featured_courses_returns_the_documented_envelope(): void
    {
        [$user] = $this->enrolledStudent();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/courses')
            ->assertOk()
            ->assertJsonStructure([
                'status', 'message',
                'data' => [['id', 'badge', 'level', 'title', 'description',
                    'duration', 'sessions', 'image', 'color', 'instructors']],
            ])
            ->assertJson(['status' => true]);
    }

    public function test_a_user_without_a_student_profile_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/courses')->assertStatus(403)->assertJson(['status' => false]);
    }

    public function test_the_routes_require_a_token(): void
    {
        $this->getJson('/api/v1/courses')->assertStatus(401);
    }

    public function test_languages_name_the_branches_that_teach_them(): void
    {
        [$user, $branch] = $this->enrolledStudent();
        $other = Branch::factory()->create(['name' => 'Homs']);

        $english = Language::factory()->create(['name' => 'English', 'courses_number' => 99]);
        Course::factory()->count(3)->create(['branch_id' => $branch->id, 'language_id' => $english->id]);
        Course::factory()->count(2)->create(['branch_id' => $other->id, 'language_id' => $english->id]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/languages')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'flag', 'total_courses',
                'branches' => [['id', 'name', 'courses']]]]])
            // Institute-wide: both branches appear, each with its own count.
            ->assertJsonFragment(['name' => 'English', 'flag' => '🇬🇧', 'total_courses' => 5])
            ->assertJsonFragment(['id' => $other->id, 'name' => 'Homs', 'courses' => 2]);
    }

    public function test_working_hours_returns_a_headline_pair_and_a_weekly_schedule(): void
    {
        [$user, $branch] = $this->enrolledStudent();

        OperatingHour::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'day' => 'Sunday',
            'open_hour' => '10:00:00', 'close_hour' => '18:00:00', 'is_closed' => false,
        ]);
        OperatingHour::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'day' => 'Friday',
            'open_hour' => null, 'close_hour' => null, 'is_closed' => true,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/working-hours')
            ->assertOk()
            ->assertJsonPath('data.working_hours.start', '10:00')
            ->assertJsonPath('data.working_hours.end', '18:00')
            ->assertJsonFragment(['day' => 'Friday', 'open' => false, 'hours' => 'CLOSED']);
    }

    public function test_working_hours_refuses_a_student_with_no_enrolment(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/working-hours')->assertStatus(422);
    }
}
