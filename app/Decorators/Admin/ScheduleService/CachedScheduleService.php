<?php

namespace App\Decorators\Admin\ScheduleService;

use App\Interfaces\Admin\ScheduleServiceInterface;
use App\Models\Holiday;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the schedule pipeline, Logged(Cached(Base)) (spec §4.5).
 *
 * ONE of the four reads is cached. `sessions()` is date-keyed and changes hourly, and
 * `appointments()` is a diary the manager expects to see the moment it is written —
 * both pass through. Holidays are the stable read: a calendar that moves a few times a
 * year, invalidated by the only write on this service.
 */
class CachedScheduleService implements ScheduleServiceInterface
{
    public function __construct(private ScheduleServiceInterface $innerService) {}

    private function versionKey(int $branchId): string
    {
        return "admin_holidays_version_{$branchId}";
    }

    /**
     * `add` before `increment` — increment on a missing key lands on 1, the same value
     * the read defaults to, so the first write would invalidate nothing. Inside
     * afterCommit so a rolled-back holiday never orphans a correct cache.
     */
    private function bump(int $branchId): void
    {
        DB::afterCommit(function () use ($branchId) {
            $key = $this->versionKey($branchId);
            Cache::add($key, 1, 3600);
            Cache::increment($key);
        });
    }

    /** Date-keyed and changing hourly — caching it would serve yesterday's timetable. */
    public function sessions(int $branchId, string $date): array
    {
        return $this->innerService->sessions($branchId, $date);
    }

    /** Not cached: this service has no appointment write to invalidate on. */
    public function appointments(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->appointments($branchId, $perPage);
    }

    public function holidays(int $branchId, int $perPage = 10): array
    {
        $version = Cache::get($this->versionKey($branchId), 1);
        $page = request()->integer('page', 1);

        return Cache::remember("admin_holidays_v{$version}_{$branchId}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->holidays($branchId, $perPage));
    }

    public function storeHoliday(int $branchId, array $data): Holiday
    {
        $holiday = $this->innerService->storeHoliday($branchId, $data);
        // Bumps the counter rather than forgetting one page: a multi-day holiday is
        // expanded into one item per day, so a single write reshuffles every page of the
        // list, not just the one the new row would have landed on.
        $this->bump($branchId);

        return $holiday;
    }
}
