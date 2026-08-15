<?php

namespace App\Decorators\Student\StudentCourseService;

use App\Interfaces\Student\StudentCourseServiceInterface;
use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentCourseService implements StudentCourseServiceInterface
{
    public function __construct(private StudentCourseServiceInterface $innerService) {}

    public function getMyCourses(int $studentId): Collection
    {
        $version = $this->version($studentId);

        return Cache::remember("student_my_courses_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->getMyCourses($studentId));
    }

    public function getCompletedCourses(int $studentId): Collection
    {
        $version = $this->version($studentId);

        return Cache::remember("student_completed_courses_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->getCompletedCourses($studentId));
    }

    public function getCourseDetails(int $studentId, int $courseId): array
    {
        $version = $this->version($studentId);

        return Cache::remember("student_course_details_v{$version}_{$studentId}_{$courseId}", 3600,
            fn () => $this->innerService->getCourseDetails($studentId, $courseId));
    }

    public function enrol(int $studentId, int $courseId): StudentCourse
    {
        $result = $this->innerService->enrol($studentId, $courseId);
        $this->bumpVersion($studentId);

        return $result;
    }

    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest
    {
        $result = $this->innerService->requestRenewal($studentId, $courseId);
        $this->bumpVersion($studentId);

        return $result;
    }

    private static function versionKey(int $studentId): string
    {
        return "student_courses_version_{$studentId}";
    }

    private function version(int $studentId): int
    {
        return (int) Cache::get(self::versionKey($studentId), 1);
    }

    /**
     * Version-key strategy: bumping one number orphans every cached list for this
     * student at once. add() first because increment() on a missing key lands on 1 —
     * the same value the read default uses — so the first write would otherwise leave
     * every cached entry live.
     */
    private function bumpVersion(int $studentId): void
    {
        self::bumpVersionFor($studentId);
    }

    /**
     * Public and static so a decorator OUTSIDE this service's own tree can orphan a
     * student's cached course lists without duplicating the key string or the
     * add-then-increment dance. CachedStudentFinanceService::recordAttendance() and
     * ::withdraw() call this: attendance increments student_course.total_attended_sessions
     * (which EnrolledCourseResource turns into the progress bar on getMyCourses(), and
     * CourseAttendanceResource turns into each session's status on getCourseDetails()),
     * and withdraw() flips student_course.ended (which getMyCourses()/
     * getCompletedCourses() partition on) — both columns this service's cache reads,
     * mutated by a write path this service never sees.
     */
    public static function bumpVersionFor(int $studentId): void
    {
        Cache::add(self::versionKey($studentId), 1, 3600);
        Cache::increment(self::versionKey($studentId));
    }
}
