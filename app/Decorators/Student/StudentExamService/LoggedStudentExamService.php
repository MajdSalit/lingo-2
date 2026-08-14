<?php

namespace App\Decorators\Student\StudentExamService;

use App\Interfaces\Student\StudentExamServiceInterface;
use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentExamService implements StudentExamServiceInterface
{
    public function __construct(private StudentExamServiceInterface $innerService) {}

    public function getExamQuestions(int $courseId, ?int $branchId): Collection
    {
        $start = microtime(true);
        Log::info("[StudentExamService] Fetching questions for Course ID: {$courseId}");

        try {
            $result = $this->innerService->getExamQuestions($courseId, $branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentExamService] Fetched questions for Course ID: {$courseId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentExamService] FAILED to fetch questions for Course ID: {$courseId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function recordSubmission(int $studentId, array $payload): void
    {
        Log::info("[StudentExamService] Recording submission for Student ID: {$studentId}");

        try {
            $this->innerService->recordSubmission($studentId, $payload);
        } catch (\Exception $e) {
            Log::error("[StudentExamService] FAILED to record submission for Student ID: {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest {
        $start = microtime(true);
        Log::info("[StudentExamService] International exam request from Student ID: {$studentId}");

        try {
            $result = $this->innerService->requestInternationalExam($studentId, $courseId, $branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentExamService] Recorded international exam request in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentExamService] FAILED international exam request for Student ID: {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
