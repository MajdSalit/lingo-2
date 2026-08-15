<?php

namespace App\Decorators\Accountant\StaffFeedService;

use App\Interfaces\Accountant\StaffFeedServiceInterface;
use App\Models\StaffTask;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * The outermost layer of the staff-feed pipeline, Logged(Cached(Base)).
 *
 * The two reads pass straight through and the one write is logged either side of the
 * call, the shape every other Logged decorator in this API uses (LoggedInventoryService
 * says why: reads are served from cache most of the time, and logging them would bury the
 * writes).
 *
 * Acknowledging a task is worth both lines even though it moves no money. It is the only
 * record anywhere that the accountant said they had done something, and the failure that
 * matters is the foreign-branch 403 — somebody ticking off a task that was never theirs.
 */
class LoggedStaffFeedService implements StaffFeedServiceInterface
{
    public function __construct(private StaffFeedServiceInterface $innerService) {}

    public function notifications(int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->notifications($branchId, $perPage);
    }

    public function tasks(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->tasks($filters, $branchId, $perPage);
    }

    public function updateTaskStatus(int $id, string $status, int $branchId): StaffTask
    {
        $start = microtime(true);
        Log::info("[StaffFeedService] Branch ID: {$branchId} moving task #{$id} to {$status}");

        try {
            $result = $this->innerService->updateTaskStatus($id, $status, $branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StaffFeedService] Task #{$result->id} is now {$status} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // The 404 for an unknown task and the 403 for another branch's both land here.
            Log::error("[StaffFeedService] FAILED to move task #{$id} to {$status} for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
