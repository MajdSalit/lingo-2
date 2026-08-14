<?php

namespace App\Traits;

use App\Models\Student;
use App\Models\StudentCourse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * BelongsToBranch filters on the authenticated user's employee.branch_id. A student has
 * no employee row, so for every student request the trait finds no employee, applies no
 * WHERE, and returns every branch's rows. `students` has no branch_id column and no
 * migration may be added, so the branch is derived from the student's latest enrolment.
 *
 * Consequence: student services filter branch_id EXPLICITLY. They never rely on the scope.
 */
trait ResolvesStudentContext
{
    protected function resolveStudent(Request $request): ?Student
    {
        return $request->user()?->student;
    }

    /** Null for a student who has not enrolled in anything yet. */
    protected function resolveStudentBranchId(Student $student): ?int
    {
        return StudentCourse::withoutGlobalScopes()
            ->where('student_id', $student->id)
            ->orderByDesc('id')
            ->value('branch_id');
    }

    protected function notAStudentResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized. Your account is not a student account.',
        ], 403);
    }

    protected function notEnrolledResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'You are not enrolled in any course yet.',
        ], 422);
    }
}
