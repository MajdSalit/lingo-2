<?php

namespace App\Decorators\Admin\InstituteService;

use App\Interfaces\Admin\InstituteServiceInterface;
use App\Models\Branch;
use Illuminate\Support\Facades\Cache;

class CachedInstituteService implements InstituteServiceInterface
{
    public function __construct(private InstituteServiceInterface $innerService) {}

    public function getInstituteInformation(int $branchId): Branch
    {
        return Cache::remember("institute_info_{$branchId}", 3600,
            fn () => $this->innerService->getInstituteInformation($branchId));
    }

    public function updateInstituteInformation(int $branchId, array $data): Branch
    {
        $result = $this->innerService->updateInstituteInformation($branchId, $data);
        Cache::forget("institute_info_{$branchId}");     // exactly one key to drop

        return $result;
    }
}
