<?php

namespace App\Decorators\Accountant\StaffFeedService;

use App\Interfaces\Accountant\StaffFeedServiceInterface;
use App\Models\StaffNotification;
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

    public function tasks(array $filters, int $branchId, int $perPage = 15, ?int $employeeId = null): LengthAwarePaginator
    {
        return $this->innerService->tasks($filters, $branchId, $perPage, $employeeId);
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

    /**
     * Logged for its refusal more than for its success: marking another branch's
     * notification read is somebody reaching into a feed that is not theirs, and the 403
     * is the only place that attempt is recorded — there is no audit action for a read.
     */
    public function markNotificationRead(int $id, int $branchId): StaffNotification
    {
        try {
            return $this->innerService->markNotificationRead($id, $branchId);
        } catch (\Exception $e) {
            Log::error("[StaffFeedService] FAILED to mark notification #{$id} read for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function createNotification(array $data, int $branchId, int $employeeId): StaffNotification
    {
        $start = microtime(true);
        Log::info("[StaffFeedService] Employee {$employeeId} composing a notification for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->createNotification($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StaffFeedService] Notification #{$result->id} sent to role '".($result->target_role ?? 'everyone')."' in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StaffFeedService] FAILED to compose a notification for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function createTask(array $data, int $branchId, int $employeeId): StaffTask
    {
        $start = microtime(true);
        Log::info("[StaffFeedService] Employee {$employeeId} raising a task at Branch ID: {$branchId}");

        try {
            $result = $this->innerService->createTask($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // Whether the typed name resolved is worth its own line: a task with no
            // assignee reads as addressed to the whole branch, and the sender who named
            // a person would never know their spelling missed.
            $assignee = $result->assignee_employee_id ?? 'unresolved';
            Log::info("[StaffFeedService] Task #{$result->id} raised for '".($result->recipient_name ?? 'the branch')."' (assignee: {$assignee}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StaffFeedService] FAILED to raise a task at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
