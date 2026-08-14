<?php

namespace App\Decorators\Admin\WorkingHoursService;

use App\Interfaces\Admin\WorkingHoursServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedWorkingHoursService implements WorkingHoursServiceInterface
{
    public function __construct(private WorkingHoursServiceInterface $innerService) {}

    public function getWorkingHours(int $branchId): Collection
    {
        return Cache::remember("working_hours_{$branchId}", 3600,
            fn () => $this->innerService->getWorkingHours($branchId));
    }

    public function editWorkingHours(int $branchId, array $workingHours): Collection
    {
        $result = $this->innerService->editWorkingHours($branchId, $workingHours);
        Cache::forget("working_hours_{$branchId}");     // exactly one key to drop

        return $result;
    }
}
