<?php

namespace App\Decorators\Student\StudentToolsService;

use App\Interfaces\Student\StudentToolsServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentToolsService implements StudentToolsServiceInterface
{
    public function __construct(private StudentToolsServiceInterface $innerService) {}

    public function getClassSummaries(int $studentId): Collection
    {
        $start = microtime(true);
        Log::info("[StudentToolsService] Fetching class summaries for Student ID: {$studentId}");

        try {
            $result = $this->innerService->getClassSummaries($studentId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentToolsService] Fetched class summaries for Student ID: {$studentId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentToolsService] FAILED for Student ID: {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
