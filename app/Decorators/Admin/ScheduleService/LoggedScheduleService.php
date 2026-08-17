<?php

namespace App\Decorators\Admin\ScheduleService;

use App\Interfaces\Admin\ScheduleServiceInterface;
use App\Models\Holiday;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * The outermost layer of the schedule pipeline, Logged(Cached(Base)).
 *
 * One write, one log line. Reads pass through.
 */
class LoggedScheduleService implements ScheduleServiceInterface
{
    public function __construct(private ScheduleServiceInterface $innerService) {}

    public function sessions(int $branchId, string $date): array
    {
        return $this->innerService->sessions($branchId, $date);
    }

    public function appointments(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->appointments($branchId, $perPage);
    }

    public function holidays(int $branchId, int $perPage = 10): array
    {
        return $this->innerService->holidays($branchId, $perPage);
    }

    public function storeHoliday(int $branchId, array $data): Holiday
    {
        try {
            $holiday = $this->innerService->storeHoliday($branchId, $data);
            // A holiday closes the branch, so the row's own dates are worth having in the
            // log to explain a day of missing sessions later.
            Log::info("[ScheduleService] Holiday #{$holiday->id} added at Branch ID: {$branchId} covering {$holiday->start_date} to {$holiday->end_date}");

            return $holiday;
        } catch (\Exception $e) {
            Log::error("[ScheduleService] FAILED to add a holiday at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
