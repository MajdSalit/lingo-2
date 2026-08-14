<?php

namespace App\Decorators\Student\StudentToolsService;

use App\Interfaces\Student\StudentToolsServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentToolsService implements StudentToolsServiceInterface
{
    public function __construct(private StudentToolsServiceInterface $innerService) {}

    public function getClassSummaries(int $studentId): Collection
    {
        // Summaries are written by teachers, not by anything on this service, so a
        // plain per-student key needs no invalidation.
        return Cache::remember("student_tools_{$studentId}", 3600,
            fn () => $this->innerService->getClassSummaries($studentId));
    }
}
