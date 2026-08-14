<?php

namespace App\Interfaces\Student;

use App\Models\StudentSessionReservation;
use App\Models\TeacherCourse;
use Illuminate\Database\Eloquent\Collection;

interface StudentSessionServiceInterface
{
    public function getBookedSessions(int $studentId): Collection;

    /** @return Collection<int, TeacherCourse> */
    public function getCourseInstructors(int $courseId): Collection;

    /** @return array{instructor_id:int, instructor_name:?string, available_slots:array, unavailable_dates:array} */
    public function getInstructorSchedule(int $teacherId, ?int $branchId): array;

    /** @param  array{course_id:int, instructor_id:int, date:string, time:string, session_type:string}  $data */
    public function bookSession(int $studentId, array $data): StudentSessionReservation;
}
