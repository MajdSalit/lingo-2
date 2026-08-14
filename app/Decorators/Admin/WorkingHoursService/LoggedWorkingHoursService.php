<?php

namespace App\Decorators\Admin\WorkingHoursService;

use App\Interfaces\Admin\WorkingHoursServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedWorkingHoursService implements WorkingHoursServiceInterface
{
    public function __construct(private WorkingHoursServiceInterface $innerService) {}

    public function getWorkingHours(int $branchId): Collection
    {
        $start = microtime(true);
        Log::info("[WorkingHoursService] Fetching working hours for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->getWorkingHours($branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[WorkingHoursService] Fetched Branch ID: {$branchId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[WorkingHoursService] FAILED to fetch Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function editWorkingHours(int $branchId, array $workingHours): Collection
    {
        $start = microtime(true);
        Log::info("[WorkingHoursService] Updating working hours for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->editWorkingHours($branchId, $workingHours);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[WorkingHoursService] Updated Branch ID: {$branchId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[WorkingHoursService] FAILED to update Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
