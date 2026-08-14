<?php

namespace App\Decorators\Admin\ProfileService;

use App\Interfaces\Admin\ProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class LoggedProfileService implements ProfileServiceInterface
{
    public function __construct(private ProfileServiceInterface $innerService) {}

    public function getPersonalInformation(int $userId): User
    {
        $start = microtime(true);
        Log::info("[ProfileService] Fetching personal information for User ID: {$userId}");

        try {
            $result = $this->innerService->getPersonalInformation($userId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[ProfileService] Fetched personal information for User ID: {$userId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[ProfileService] FAILED to fetch User ID: {$userId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updatePersonalInformation(int $userId, array $data): User
    {
        $start = microtime(true);
        Log::info("[ProfileService] Updating personal information for User ID: {$userId}");

        try {
            $result = $this->innerService->updatePersonalInformation($userId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[ProfileService] Updated personal information for User ID: {$userId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[ProfileService] FAILED to update User ID: {$userId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updateAvatar(int $userId, UploadedFile $avatar): User
    {
        $start = microtime(true);
        Log::info("[ProfileService] Updating avatar for User ID: {$userId}");

        try {
            $result = $this->innerService->updateAvatar($userId, $avatar);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[ProfileService] Updated avatar for User ID: {$userId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[ProfileService] FAILED to update avatar for User ID: {$userId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
