<?php

namespace App\Decorators\Admin\RemovedUserService;

use App\Interfaces\Admin\RemovedUserServiceInterface;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedRemovedUserService implements RemovedUserServiceInterface
{
    public function __construct(private RemovedUserServiceInterface $innerService) {}

    public function getAllRemovedUsersPaginated(int $perPage = 10): LengthAwarePaginator
    {
        $start = microtime(true);
        Log::info('[RemovedUserService] Fetching removed users');

        try {
            $result = $this->innerService->getAllRemovedUsersPaginated($perPage);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[RemovedUserService] Fetched removed users in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[RemovedUserService] FAILED to fetch removed users: '.$e->getMessage());
            throw $e;
        }
    }

    public function activate(int $userId): User
    {
        $start = microtime(true);
        Log::info("[RemovedUserService] Activating User ID: {$userId}");

        try {
            $result = $this->innerService->activate($userId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[RemovedUserService] Activated User ID: {$userId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[RemovedUserService] FAILED to activate User ID: {$userId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
