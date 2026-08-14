<?php

namespace App\Decorators\Admin\InstituteService;

use App\Interfaces\Admin\InstituteServiceInterface;
use App\Models\Branch;
use Illuminate\Support\Facades\Log;

class LoggedInstituteService implements InstituteServiceInterface
{
    public function __construct(private InstituteServiceInterface $innerService) {}

    public function getInstituteInformation(int $branchId): Branch
    {
        $start = microtime(true);
        Log::info("[InstituteService] Fetching institute information for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->getInstituteInformation($branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InstituteService] Fetched Branch ID: {$branchId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InstituteService] FAILED to fetch Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updateInstituteInformation(int $branchId, array $data): Branch
    {
        $start = microtime(true);
        Log::info("[InstituteService] Updating institute information for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->updateInstituteInformation($branchId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InstituteService] Updated Branch ID: {$branchId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InstituteService] FAILED to update Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
