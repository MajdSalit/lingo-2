<?php

namespace App\Decorators\Student\StudentCourseService;

use App\Interfaces\Student\StudentCourseServiceInterface;
use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentCourseService implements StudentCourseServiceInterface
{
    public function __construct(private StudentCourseServiceInterface $innerService) {}

    public function getMyCourses(int $studentId): Collection
    {
        return $this->trace("Fetching active courses for Student ID: {$studentId}",
            fn () => $this->innerService->getMyCourses($studentId));
    }

    public function getCompletedCourses(int $studentId): Collection
    {
        return $this->trace("Fetching completed courses for Student ID: {$studentId}",
            fn () => $this->innerService->getCompletedCourses($studentId));
    }

    public function getCourseDetails(int $studentId, int $courseId): array
    {
        return $this->trace("Fetching Course ID: {$courseId} details for Student ID: {$studentId}",
            fn () => $this->innerService->getCourseDetails($studentId, $courseId));
    }

    public function enrol(int $studentId, int $courseId): StudentCourse
    {
        return $this->trace("Enrolling Student ID: {$studentId} in Course ID: {$courseId}",
            fn () => $this->innerService->enrol($studentId, $courseId));
    }

    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest
    {
        return $this->trace("Renewing Course ID: {$courseId} for Student ID: {$studentId}",
            fn () => $this->innerService->requestRenewal($studentId, $courseId));
    }

    private function trace(string $message, callable $call): mixed
    {
        $start = microtime(true);
        Log::info("[StudentCourseService] {$message}");

        try {
            $result = $call();
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentCourseService] Done: {$message} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentCourseService] FAILED: {$message}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
