<?php

namespace App\Decorators\Student\StudentSessionService;

use App\Interfaces\Student\StudentSessionServiceInterface;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentSessionService implements StudentSessionServiceInterface
{
    public function __construct(private StudentSessionServiceInterface $innerService) {}

    public function getBookedSessions(int $studentId): Collection
    {
        return $this->trace("Fetching booked sessions for Student ID: {$studentId}",
            fn () => $this->innerService->getBookedSessions($studentId));
    }

    public function getCourseInstructors(int $courseId): Collection
    {
        return $this->trace("Fetching instructors for Course ID: {$courseId}",
            fn () => $this->innerService->getCourseInstructors($courseId));
    }

    public function getInstructorSchedule(int $teacherId, ?int $branchId): array
    {
        return $this->trace("Fetching schedule for Teacher ID: {$teacherId}",
            fn () => $this->innerService->getInstructorSchedule($teacherId, $branchId));
    }

    public function bookSession(int $studentId, array $data): StudentSessionReservation
    {
        return $this->trace(
            "Booking a session for Student ID: {$studentId} with Teacher ID: {$data['instructor_id']}",
            fn () => $this->innerService->bookSession($studentId, $data)
        );
    }

    private function trace(string $message, callable $call): mixed
    {
        $start = microtime(true);
        Log::info("[StudentSessionService] {$message}");

        try {
            $result = $call();
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentSessionService] Done: {$message} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentSessionService] FAILED: {$message}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
