<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Services\Admin\CourseService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeCourse(): Course
    {
        // forceCreate throughout: Course::$fillable omits several of the NOT NULL columns
        // below, so a plain create() would silently drop them and hit the constraint.
        return Course::forceCreate([
            'course_name' => 'English Level 1',
            'branch_id' => Branch::factory()->create()->id,
            'language_id' => Language::create(['name' => 'English'])->id,
            // forceCreate: Level declares no $fillable, so it is fully mass-assignment guarded
            'level_id' => Level::forceCreate(['name' => 'A1'])->id,
            'description' => 'An introductory course.',
            'price_in_dollar' => 100,
            'price_in_new_syp' => 100000,
            'session_count' => 28,
            'duration' => 120,
        ]);
    }

    public function test_get_course_details_returns_the_course_with_teachers_eager_loaded(): void
    {
        $course = $this->makeCourse();

        $result = (new CourseService)->getCourseDetails($course->id);

        $this->assertSame($course->id, $result->id);
        // The service eager loads teachers to avoid the N+1 trap
        $this->assertTrue($result->relationLoaded('teachers'));
    }

    public function test_get_course_details_throws_when_the_course_does_not_exist(): void
    {
        $this->expectException(ModelNotFoundException::class);

        (new CourseService)->getCourseDetails(999999);
    }
}
