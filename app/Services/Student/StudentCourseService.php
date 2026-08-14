<?php

namespace App\Services\Student;

use App\Enums\LibraryFileType;
use App\Enums\SessionRenewRequestStatus;
use App\Interfaces\Student\StudentCourseServiceInterface;
use App\Models\Course;
use App\Models\CourseSessionRenewRequest;
use App\Models\LibraryFile;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Override;

class StudentCourseService implements StudentCourseServiceInterface
{
    #[Override]
    public function getMyCourses(int $studentId): Collection
    {
        // withoutGlobalScopes() on the outer query AND on every branch-scoped relation.
        // A student's enrolments span branches, but BelongsToBranch pins reads to the
        // authenticated user's employee.branch_id — and EmployeeSeeder gives students an
        // employee row too, so the scope really does fire. Without unscoping the eager
        // loads, `course` came back null for every enrolment outside that one branch.
        return StudentCourse::withoutGlobalScopes()
            ->with([
                'course' => fn ($query) => $query->withoutGlobalScope('branch'),
                'course.level',
                'course.teachers',
                'course.teachers.employee' => fn ($query) => $query->withoutGlobalScope('branch'),
                'course.teachers.employee.user',
            ])
            ->where('student_id', $studentId)
            ->where('ended', false)
            ->orderByDesc('id')
            ->get();
    }

    #[Override]
    public function getCompletedCourses(int $studentId): Collection
    {
        return StudentCourse::withoutGlobalScopes()
            ->with([
                'course' => fn ($query) => $query->withoutGlobalScope('branch'),
                'course.language',
            ])
            ->where('student_id', $studentId)
            ->where('ended', true)
            ->orderByDesc('updated_at')
            ->get();
    }

    #[Override]
    public function getCourseDetails(int $studentId, int $courseId): array
    {
        // firstOrFail(): a student may only read a course they are enrolled in.
        $enrolment = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->firstOrFail();

        $attendance = StudentSessionReservation::with([
            'lessonPlan.teacher',
            'lessonPlan.teacher.employee' => fn ($query) => $query->withoutGlobalScope('branch'),
            'lessonPlan.teacher.employee.user',
        ])
            ->where('student_course_id', $enrolment->id)
            ->orderBy('session_date')
            ->get();

        $files = LibraryFile::withoutGlobalScope('branch')
            ->where('course_id', $courseId)
            ->where('branch_id', $enrolment->branch_id)
            ->get();

        return [
            'enrolment' => $enrolment,
            'attendance' => $attendance,
            // file_type is cast to LibraryFileType on the model, so compare against the enum.
            'documents' => $files->where('file_type', LibraryFileType::PDF)->values(),
            'audio' => $files->where('file_type', LibraryFileType::AUDIO)->values(),
        ];
    }

    #[Override]
    public function enrol(int $studentId, int $courseId): StudentCourse
    {
        return DB::transaction(function () use ($studentId, $courseId) {
            $course = Course::withoutGlobalScope('branch')->findOrFail($courseId);

            $existing = StudentCourse::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->where('course_id', $courseId)
                ->first();

            // Idempotent: tapping "book" twice is not an error, and there is no unique
            // index on (student_id, course_id) to lean on.
            if ($existing) {
                return $existing;
            }

            return StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $studentId,
                'course_id' => $course->id,
                'branch_id' => $course->branch_id,
                'start_date' => now()->toDateString(),
                'ended' => false,
                // A new enrolment has been paid nothing yet; payments are recorded
                // against the treasury when they happen.
                'paid' => 0,
                'total_price' => $course->price_in_new_syp,
                'total_attended_sessions' => 0,
            ]);
        });
    }

    #[Override]
    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest
    {
        $enrolment = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->firstOrFail();

        // The student only asks. How many sessions the renewal buys and what it costs
        // are the admin's call, made per student, so both stay null until an admin
        // actions the request.
        return CourseSessionRenewRequest::withoutGlobalScopes()->create([
            'student_course_id' => $enrolment->id,
            'branch_id' => $enrolment->branch_id,
            'renewal_sessions_count' => null,
            'price' => null,
            'status' => SessionRenewRequestStatus::PENDING->value,
        ]);
    }
}
