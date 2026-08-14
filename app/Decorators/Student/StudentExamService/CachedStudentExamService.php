<?php

namespace App\Decorators\Student\StudentExamService;

use App\Interfaces\Student\StudentExamServiceInterface;
use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentExamService implements StudentExamServiceInterface
{
    public function __construct(private StudentExamServiceInterface $innerService) {}

    public function getExamQuestions(int $courseId, ?int $branchId): Collection
    {
        // The question bank is written by admins, not students, so nothing on this
        // service invalidates it — a plain key is enough.
        $scope = $branchId === null ? 'all' : (string) $branchId;

        return Cache::remember("student_exam_questions_{$courseId}_{$scope}", 3600,
            fn () => $this->innerService->getExamQuestions($courseId, $branchId));
    }

    public function recordSubmission(int $studentId, array $payload): void
    {
        // Nothing is stored, so nothing is cached and nothing needs dropping.
        $this->innerService->recordSubmission($studentId, $payload);
    }

    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest {
        // No read method on this service exposes these requests, so there is no key to bump.
        return $this->innerService->requestInternationalExam($studentId, $courseId, $branchId);
    }
}
