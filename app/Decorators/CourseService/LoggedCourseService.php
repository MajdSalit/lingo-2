<?php

namespace App\Decorators\CourseService;

use App\Interfaces\AdminInterfaces\CourseServiceInterface;
use App\Models\Course;
use Illuminate\Support\Facades\Log;

class LoggedCourseService implements CourseServiceInterface
{
    public function __construct(private CourseServiceInterface $innerService) {}

    public function getCourseDetails(int $courseId): Course
    {
        // AOP: Cross-Cutting Concern (Logging - Before execution)
        $startTime = microtime(true);
        Log::info("[CourseService] Fetching details for Course ID: {$courseId}");

        try {
            // Execute the inner service (which might be the Cache, or the DB!)
            $result = $this->innerService->getCourseDetails($courseId);
            
            // AOP: Cross-Cutting Concern (Logging - After success)
            $executionTime = round((microtime(true) - $startTime) * 1000, 2);
            Log::info("[CourseService] Successfully fetched Course ID: {$courseId} in {$executionTime}ms");

            return $result;

        } catch (\Exception $e) {
            // AOP: Cross-Cutting Concern (Logging - On Failure)
            Log::error("[CourseService] FAILED to fetch Course ID: {$courseId}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}