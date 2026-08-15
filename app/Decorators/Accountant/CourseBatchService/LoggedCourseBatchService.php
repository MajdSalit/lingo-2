<?php

namespace App\Decorators\Accountant\CourseBatchService;

use App\Interfaces\Accountant\CourseBatchServiceInterface;
use App\Models\CourseBatch;
use Illuminate\Support\Facades\Log;

/**
 * The outermost layer of the courses pipeline, Logged(Cached(Base)).
 *
 * The two reads pass straight through and the one write is logged either side of the
 * call, the shape every other Logged decorator in this API uses (LoggedInventoryService
 * says why: reads are served from cache most of the time, and logging them would bury the
 * writes).
 *
 * Opening a cohort is worth both lines. It is the largest single write in this API —
 * one request can insert a batch, 365 sessions and 365 lesson plans — and the failure
 * that matters most is the one where a schedule could not be placed, which a caller will
 * later insist never happened.
 */
class LoggedCourseBatchService implements CourseBatchServiceInterface
{
    public function __construct(private CourseBatchServiceInterface $innerService) {}

    /** A log line must never be what breaks a batch write. */
    private function scalar(mixed $value, string $fallback = 'unknown'): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : $fallback;
    }

    public function courses(int $branchId): array
    {
        return $this->innerService->courses($branchId);
    }

    public function createBatch(array $data, int $branchId, int $employeeId): CourseBatch
    {
        $start = microtime(true);
        $course = $this->scalar($data['courseId'] ?? null);
        $total = $this->scalar($data['totalSessions'] ?? null, '0');
        Log::info("[CourseBatchService] Employee {$employeeId} opening a batch of course {$course} at Branch ID: {$branchId} with {$total} session(s)");

        try {
            $result = $this->innerService->createBatch($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            $sessions = $result->relationLoaded('sessions') ? $result->sessions->count() : 0;
            Log::info("[CourseBatchService] Opened batch #{$result->id} ({$result->code}) for instructor {$result->instructor_name} starting {$this->scalar($result->start_date?->toDateString())} with {$sessions} generated session(s) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // The 403 for a foreign branch and the 422 for a schedule that cannot be
            // placed both land here, and both are refusals somebody will later dispute.
            Log::error("[CourseBatchService] FAILED to open a batch of course {$course} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function contractPdf(int $courseId): array
    {
        return $this->innerService->contractPdf($courseId);
    }
}
