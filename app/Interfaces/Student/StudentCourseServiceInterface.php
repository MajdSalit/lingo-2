<?php

namespace App\Interfaces\Student;

use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;

interface StudentCourseServiceInterface
{
    public function getMyCourses(int $studentId): Collection;

    public function getCompletedCourses(int $studentId): Collection;

    /**
     * @return array{enrolment: StudentCourse, attendance: Collection,
     *     documents: \Illuminate\Support\Collection, audio: \Illuminate\Support\Collection}
     */
    public function getCourseDetails(int $studentId, int $courseId): array;

    public function enrol(int $studentId, int $courseId): StudentCourse;

    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest;
}
