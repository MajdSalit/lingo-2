<?php

namespace App\Decorators\Admin\PlacementTestService;

use App\Interfaces\Admin\PlacementTestServiceInterface;
use App\Models\PlacementTest;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedPlacementTestService implements PlacementTestServiceInterface
{
    public function __construct(private PlacementTestServiceInterface $innerService) {}

    public function getAllPaginated(int $perPage = 10): LengthAwarePaginator
    {
        // Version-key strategy: cache tags aren't available on CACHE_DRIVER=file,
        // so bumping a version number orphans every cached page at once.
        $version = Cache::get('placement_tests_version', 1);
        $page = request()->integer('page', 1);

        return Cache::remember("placement_tests_v{$version}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->getAllPaginated($perPage));
    }

    public function create(array $data, array $files): PlacementTest
    {
        $result = $this->innerService->create($data, $files);
        Cache::increment('placement_tests_version');   // orphans every cached page at once

        return $result;
    }

    public function update(int $id, array $data, array $files): PlacementTest
    {
        $result = $this->innerService->update($id, $data, $files);
        Cache::increment('placement_tests_version');

        return $result;
    }

    public function delete(int $id): bool
    {
        $result = $this->innerService->delete($id);
        Cache::increment('placement_tests_version');

        return $result;
    }
}
