<?php

namespace App\Decorators\Student\StudentSessionService;

use App\Interfaces\Student\StudentSessionServiceInterface;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentSessionService implements StudentSessionServiceInterface
{
    public function __construct(private StudentSessionServiceInterface $innerService) {}

    public function getBookedSessions(int $studentId): Collection
    {
        $version = (int) Cache::get("student_sessions_version_{$studentId}", 1);

        return Cache::remember("student_booked_sessions_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->getBookedSessions($studentId));
    }

    public function getCourseInstructors(int $courseId): Collection
    {
        // Deliberately uncached: a two-row pivot lookup is cheaper than the round trip.
        return $this->innerService->getCourseInstructors($courseId);
    }

    public function getInstructorSchedule(int $teacherId, ?int $branchId): array
    {
        $version = (int) Cache::get("student_instructor_schedule_version_{$teacherId}", 1);
        $scope = $branchId === null ? 'all' : (string) $branchId;

        return Cache::remember("student_instructor_schedule_v{$version}_{$teacherId}_{$scope}", 3600,
            fn () => $this->innerService->getInstructorSchedule($teacherId, $branchId));
    }

    public function bookSession(int $studentId, array $data): StudentSessionReservation
    {
        $result = $this->innerService->bookSession($studentId, $data);

        // A booking changes two things: the student's own list, and the free slots
        // every other student sees for that instructor.
        $this->bump("student_sessions_version_{$studentId}");
        $this->bump("student_instructor_schedule_version_{$data['instructor_id']}");

        return $result;
    }

    /**
     * add() first: increment() on a missing key lands on 1, the same value the read
     * default uses, so the first write would otherwise leave the cache live.
     */
    private function bump(string $key): void
    {
        Cache::add($key, 1, 3600);
        Cache::increment($key);
    }
}
