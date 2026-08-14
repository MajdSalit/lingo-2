<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Student\StudentCatalogService\CachedStudentCatalogService;
use App\Interfaces\Student\StudentCatalogServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedStudentCatalogServiceTest extends TestCase
{
    public function test_featured_courses_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(StudentCatalogServiceInterface::class);
        $inner->shouldReceive('getFeaturedCourses')->once()->andReturn(new Collection);

        $decorator = new CachedStudentCatalogService($inner);
        $decorator->getFeaturedCourses(3);
        $decorator->getFeaturedCourses(3);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }

    public function test_each_branch_gets_its_own_cache_entry(): void
    {
        $inner = Mockery::mock(StudentCatalogServiceInterface::class);
        $inner->shouldReceive('getFeaturedCourses')->twice()->andReturn(new Collection);

        $decorator = new CachedStudentCatalogService($inner);
        $decorator->getFeaturedCourses(3);
        $decorator->getFeaturedCourses(4);   // different branch => different key

        $this->addToAssertionCount(1);
    }

    public function test_a_null_branch_uses_the_institute_wide_key(): void
    {
        $inner = Mockery::mock(StudentCatalogServiceInterface::class);
        $inner->shouldReceive('getFacultyMembers')->once()->andReturn(new Collection);

        (new CachedStudentCatalogService($inner))->getFacultyMembers(null);

        $this->assertTrue(Cache::has('student_faculty_all'));
    }
}
