<?php

namespace App\Decorators\Admin\PlacementTestService;

use App\Interfaces\Admin\PlacementTestServiceInterface;
use App\Models\PlacementTest;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedPlacementTestService implements PlacementTestServiceInterface
{
    public function __construct(private PlacementTestServiceInterface $innerService) {}

    public function getAllPaginated(int $perPage = 10): LengthAwarePaginator
    {
        $start = microtime(true);
        Log::info('[PlacementTestService] Fetching placement tests');

        try {
            $result = $this->innerService->getAllPaginated($perPage);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[PlacementTestService] Fetched placement tests in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[PlacementTestService] FAILED to fetch placement tests: '.$e->getMessage());
            throw $e;
        }
    }

    public function create(array $data, array $files): PlacementTest
    {
        $start = microtime(true);
        Log::info('[PlacementTestService] Creating placement test');

        try {
            $result = $this->innerService->create($data, $files);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[PlacementTestService] Created placement test ID: {$result->id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[PlacementTestService] FAILED to create placement test: '.$e->getMessage());
            throw $e;
        }
    }

    public function update(int $id, array $data, array $files): PlacementTest
    {
        $start = microtime(true);
        Log::info("[PlacementTestService] Updating placement test ID: {$id}");

        try {
            $result = $this->innerService->update($id, $data, $files);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[PlacementTestService] Updated placement test ID: {$id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[PlacementTestService] FAILED to update placement test ID: {$id}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function delete(int $id): bool
    {
        $start = microtime(true);
        Log::info("[PlacementTestService] Deleting placement test ID: {$id}");

        try {
            $result = $this->innerService->delete($id);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[PlacementTestService] Deleted placement test ID: {$id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[PlacementTestService] FAILED to delete placement test ID: {$id}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
