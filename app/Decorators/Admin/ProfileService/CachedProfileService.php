<?php

namespace App\Decorators\Admin\ProfileService;

use App\Interfaces\Admin\ProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

class CachedProfileService implements ProfileServiceInterface
{
    public function __construct(private ProfileServiceInterface $innerService) {}

    public function getPersonalInformation(int $userId): User
    {
        return Cache::remember("profile_{$userId}", 3600,
            fn () => $this->innerService->getPersonalInformation($userId));
    }

    public function updatePersonalInformation(int $userId, array $data): User
    {
        $result = $this->innerService->updatePersonalInformation($userId, $data);
        Cache::forget("profile_{$userId}");     // exactly one key to drop

        return $result;
    }

    public function updateAvatar(int $userId, UploadedFile $avatar): User
    {
        $result = $this->innerService->updateAvatar($userId, $avatar);
        Cache::forget("profile_{$userId}");

        return $result;
    }
}
