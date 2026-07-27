<?php

namespace App\Decorators\CourseService;

use App\Interfaces\AdminInterfaces\CourseServiceInterface;
use App\Models\Course;
use Illuminate\Support\Facades\Cache;

class CachedCourseService implements CourseServiceInterface
{
    // Inject the "inner" layer of the nesting doll
    public function __construct(private CourseServiceInterface $innerService) {}

    public function getCourseDetails(int $courseId): Course
    {
        // AOP: Cross-Cutting Concern (Caching)
        $cacheKey = "course_details_{$courseId}";
        $ttl = 3600; // 1 hour

        return Cache::remember($cacheKey, $ttl, function () use ($courseId) {
            // If not in cache, let the inner service do the heavy database lifting!
            return $this->innerService->getCourseDetails($courseId);
        });
    }
}