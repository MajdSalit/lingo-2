<?php

namespace App\Decorators\Admin\ReportsService;

use App\Interfaces\Admin\ReportsServiceInterface;
use App\Models\Announcement;
use App\Models\Complaint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the reports pipeline, Logged(Cached(Base)) (spec §4.5).
 *
 * Four of the nine methods are cached; the rest pass straight through. The three
 * computed reports carry no invalidation at all — they aggregate treasury and inventory
 * history that this service never writes, so a TTL is the only honest expiry. Only the
 * announcement list has a version counter, because this service owns its writes.
 */
class CachedReportsService implements ReportsServiceInterface
{
    public function __construct(private ReportsServiceInterface $innerService) {}

    private function versionKey(int $branchId): string
    {
        return "admin_announcements_version_{$branchId}";
    }

    /**
     * Orphans every cached announcement payload for this branch at once by moving the
     * version the key is built from.
     *
     * `add` before `increment`: increment on a missing key lands on 1 in Redis, which is
     * exactly the default the read below uses — so the first-ever write would silently
     * fail to invalidate anything.
     *
     * Deferred to the outermost commit so a rolled-back write never orphans a
     * still-correct cache. afterCommit() fires immediately when no transaction is open,
     * and DOES fire under RefreshDatabase, which is why the invalidation tests work.
     */
    private function bump(int $branchId): void
    {
        DB::afterCommit(function () use ($branchId) {
            $key = $this->versionKey($branchId);
            Cache::add($key, 1, 3600);
            Cache::increment($key);
        });
    }

    public function overview(int $branchId): array
    {
        // No counter: the cards aggregate treasury history this service never writes.
        return Cache::remember("admin_reports_overview_{$branchId}", 3600,
            fn () => $this->innerService->overview($branchId));
    }

    public function financial(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        $page = request()->integer('page', 1);

        return Cache::remember("admin_financial_reports_{$branchId}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->financial($branchId, $perPage));
    }

    public function inventory(int $branchId, string $filter, int $perPage = 10): LengthAwarePaginator
    {
        $page = request()->integer('page', 1);

        // The filter is part of the key: Daily and Yearly are different reports over the
        // same shelf, and sharing a key would serve one window's `change` under the
        // other's label.
        return Cache::remember("admin_inventory_reports_{$branchId}_{$filter}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->inventory($branchId, $filter, $perPage));
    }

    /**
     * Deliberately NOT cached: a complaint queue an hour out of date is a support
     * failure, not a slow page (spec §4.5).
     */
    public function complaints(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->complaints($branchId, $perPage);
    }

    /** Not cached, and nothing to invalidate — the queue it feeds is read live. */
    public function resolveComplaint(int $branchId, int $id, string $status, int $employeeId): Complaint
    {
        return $this->innerService->resolveComplaint($branchId, $id, $status, $employeeId);
    }

    public function announcements(int $branchId): Collection
    {
        $version = Cache::get($this->versionKey($branchId), 1);

        return Cache::remember("admin_announcements_v{$version}_{$branchId}", 3600,
            fn () => $this->innerService->announcements($branchId));
    }

    public function storeAnnouncement(int $branchId, int $adminUserId, array $data): Announcement
    {
        $announcement = $this->innerService->storeAnnouncement($branchId, $adminUserId, $data);
        $this->bump($branchId);

        return $announcement;
    }

    public function updateAnnouncement(int $branchId, int $id, array $data): Announcement
    {
        $announcement = $this->innerService->updateAnnouncement($branchId, $id, $data);
        $this->bump($branchId);

        return $announcement;
    }

    public function deleteAnnouncement(int $branchId, int $id): void
    {
        $this->innerService->deleteAnnouncement($branchId, $id);
        $this->bump($branchId);
    }
}
