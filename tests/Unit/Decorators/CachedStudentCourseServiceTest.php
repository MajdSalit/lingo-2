<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Student\StudentCourseService\CachedStudentCourseService;
use App\Interfaces\Student\StudentCourseServiceInterface;
use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedStudentCourseServiceTest extends TestCase
{
    public function test_my_courses_is_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('getMyCourses')->once()->andReturn(new Collection);

        $decorator = new CachedStudentCourseService($inner);
        $decorator->getMyCourses(7);
        $decorator->getMyCourses(7);

        $this->addToAssertionCount(1);
    }

    public function test_enrolling_orphans_the_students_cached_lists(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('getMyCourses')->twice()->andReturn(new Collection);
        $inner->shouldReceive('enrol')->once()->andReturn(new StudentCourse);

        $decorator = new CachedStudentCourseService($inner);
        $decorator->getMyCourses(7);
        $decorator->enrol(7, 100);
        $decorator->getMyCourses(7);   // version bumped => cache miss => inner hit again

        $this->addToAssertionCount(1);
    }

    /** increment() on a missing key lands on 1, which equals the read default. */
    public function test_the_very_first_write_still_invalidates(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('requestRenewal')->once()->andReturn(new CourseSessionRenewRequest);

        (new CachedStudentCourseService($inner))->requestRenewal(7, 100);

        $this->assertGreaterThan(1, (int) Cache::get('student_courses_version_7'));
    }

    public function test_one_students_cache_is_not_shared_with_another(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('getMyCourses')->twice()->andReturn(new Collection);

        $decorator = new CachedStudentCourseService($inner);
        $decorator->getMyCourses(7);
        $decorator->getMyCourses(8);

        $this->addToAssertionCount(1);
    }
}
