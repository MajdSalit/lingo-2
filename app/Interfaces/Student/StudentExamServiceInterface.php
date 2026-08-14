<?php

namespace App\Interfaces\Student;

use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;

interface StudentExamServiceInterface
{
    public function getExamQuestions(int $courseId, ?int $branchId): Collection;

    /** No attempts table exists — the payload is logged, not stored. */
    public function recordSubmission(int $studentId, array $payload): void;

    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest;
}
