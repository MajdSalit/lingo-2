<?php

namespace App\Decorators\Admin\ReportsService;

use App\Interfaces\Admin\ReportsServiceInterface;
use App\Models\Announcement;
use App\Models\Complaint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The outermost layer of the reports pipeline, Logged(Cached(Base)).
 *
 * Reads pass straight through: they are served from cache most of the time and logging
 * them would bury the four writes. Each write logs the acting branch and the affected id
 * and NOTHING else — announcement bodies and complaint text carry names, and the reports
 * they sit beside carry money figures (spec §4.5).
 */
class LoggedReportsService implements ReportsServiceInterface
{
    public function __construct(private ReportsServiceInterface $innerService) {}

    public function overview(int $branchId): array
    {
        return $this->innerService->overview($branchId);
    }

    public function financial(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->financial($branchId, $perPage);
    }

    public function inventory(int $branchId, string $filter, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->inventory($branchId, $filter, $perPage);
    }

    public function complaints(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->complaints($branchId, $perPage);
    }

    public function resolveComplaint(int $branchId, int $id, string $status, int $employeeId): Complaint
    {
        try {
            $complaint = $this->innerService->resolveComplaint($branchId, $id, $status, $employeeId);
            // The triage decision is the auditable part: who moved the complaint and to
            // what. The complaint's text is not logged.
            Log::info("[ReportsService] Employee {$employeeId} moved complaint #{$id} to {$status} at Branch ID: {$branchId}");

            return $complaint;
        } catch (\Exception $e) {
            Log::error("[ReportsService] FAILED to move complaint #{$id} to {$status} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function announcements(int $branchId): Collection
    {
        return $this->innerService->announcements($branchId);
    }

    public function storeAnnouncement(int $branchId, int $adminUserId, array $data): Announcement
    {
        try {
            $announcement = $this->innerService->storeAnnouncement($branchId, $adminUserId, $data);
            Log::info("[ReportsService] User {$adminUserId} posted announcement #{$announcement->id} at Branch ID: {$branchId}");

            return $announcement;
        } catch (\Exception $e) {
            Log::error("[ReportsService] FAILED to post an announcement at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updateAnnouncement(int $branchId, int $id, array $data): Announcement
    {
        try {
            $announcement = $this->innerService->updateAnnouncement($branchId, $id, $data);
            Log::info("[ReportsService] Announcement #{$id} edited at Branch ID: {$branchId}");

            return $announcement;
        } catch (\Exception $e) {
            Log::error("[ReportsService] FAILED to edit announcement #{$id} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function deleteAnnouncement(int $branchId, int $id): void
    {
        try {
            $this->innerService->deleteAnnouncement($branchId, $id);
            Log::info("[ReportsService] Announcement #{$id} withdrawn at Branch ID: {$branchId}");
        } catch (\Exception $e) {
            Log::error("[ReportsService] FAILED to withdraw announcement #{$id} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
