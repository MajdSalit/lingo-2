<?php

namespace App\Services\Student;

use App\Enums\InternationalExamRequestStatus;
use App\Interfaces\Student\StudentExamServiceInterface;
use App\Models\QuizQuestion;
use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Override;

class StudentExamService implements StudentExamServiceInterface
{
    /** No column records what an international exam costs. */
    private const INTERNATIONAL_EXAM_PRICE = 500000;   // TODO: Calculate dynamically later

    #[Override]
    public function getExamQuestions(int $courseId, ?int $branchId): Collection
    {
        return QuizQuestion::withoutGlobalScopes()
            ->with('answers')
            ->where('course_id', $courseId)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->orderBy('id')
            ->get();
    }

    #[Override]
    public function recordSubmission(int $studentId, array $payload): void
    {
        // TODO: Calculate dynamically later — there is no attempts/answers table to
        // write to, so scoring is impossible. The payload is logged so nothing is lost
        // until a migration is allowed.
        Log::info('[StudentExamService] Exam submission received', [
            'student_id' => $studentId,
            'exam_id' => $payload['exam_id'] ?? null,
            'answers' => $payload['answers'] ?? [],
            'time_taken_seconds' => $payload['time_taken_seconds'] ?? null,
        ]);
    }

    #[Override]
    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest {
        // This table keeps student_id AND course_id: course_id is the course itself,
        // not an enrolment, so the student is not derivable from it.
        return StudentInternationalExamRequest::withoutGlobalScopes()->create([
            'student_id' => $studentId,
            'course_id' => $courseId,
            'branch_id' => $branchId,
            'price' => self::INTERNATIONAL_EXAM_PRICE,
            'status' => InternationalExamRequestStatus::PENDING->value,
            'notes' => 'Requested through the student application.',
        ]);
    }
}
