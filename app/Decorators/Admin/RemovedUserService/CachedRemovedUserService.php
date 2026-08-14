<?php

namespace App\Decorators\Admin\RemovedUserService;

use App\Interfaces\Admin\RemovedUserServiceInterface;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedRemovedUserService implements RemovedUserServiceInterface
{
    public function __construct(private RemovedUserServiceInterface $innerService) {}

    public function getAllRemovedUsersPaginated(int $perPage = 10): LengthAwarePaginator
    {
        // Version-key strategy: cache tags aren't available on CACHE_DRIVER=file,
        // so bumping a version number orphans every cached page at once.
        $version = Cache::get('removed_users_version', 1);
        $page = request()->integer('page', 1);

        return Cache::remember("removed_users_v{$version}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->getAllRemovedUsersPaginated($perPage));
    }

    public function activate(int $userId): User
    {
        // 1. Execute the database update
        $result = $this->innerService->activate($userId);

        // 2. Increment the version to orphan all old paginated caches
        // We capture the new version number to use in our eager refresh key.
        $newVersion = Cache::increment('removed_users_version');

        // 3. 🚀 EAGER REFRESH (Write-Through Pattern)
        // We fetch the current page the request was made from. Since Laravel's
        // paginator automatically reads the page from the active Request,
        // calling the inner service here will fetch the exact page the admin is on.
        $page = request()->integer('page', 1);
        $perPage = 10; // Must match the default or request parameter used in your controller

        $freshData = $this->innerService->getAllRemovedUsersPaginated($perPage);

        // 4. Push the fresh page directly into the cache using the new version
        Cache::put("removed_users_v{$newVersion}_page_{$page}_{$perPage}", $freshData, 3600);

        return $result;
    }
}
