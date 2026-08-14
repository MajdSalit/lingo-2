<?php

namespace App\Services\Student;

use App\Interfaces\Student\StudentToolsServiceInterface;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\StudentSessionSummary;
use Illuminate\Database\Eloquent\Collection;
use Override;

class StudentToolsService implements StudentToolsServiceInterface
{
    #[Override]
    public function getClassSummaries(int $studentId): Collection
    {
        // student_session_summaries -> reservation -> student_course -> student.
        // The summary table stores neither student_id nor student_course_id.
        $enrolmentIds = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->pluck('id');

        $reservationIds = StudentSessionReservation::whereIn('student_course_id', $enrolmentIds)
            ->pluck('id');

        return StudentSessionSummary::withoutGlobalScopes()
            ->with([
                'reservation',
                'reservation.studentCourse' => fn ($query) => $query->withoutGlobalScopes(),
                'reservation.studentCourse.course' => fn ($query) => $query->withoutGlobalScope('branch'),
                'reservation.studentCourse.course.level',
            ])
            ->whereIn('student_session_reservation_id', $reservationIds)
            ->orderByDesc('id')
            ->get();
    }
}
