<?php

namespace App\Decorators\Student\StudentCatalogService;

use App\Interfaces\Student\StudentCatalogServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentCatalogService implements StudentCatalogServiceInterface
{
    public function __construct(private StudentCatalogServiceInterface $innerService) {}

    public function getFeaturedCourses(?int $branchId): Collection
    {
        return $this->trace('featured courses', $branchId,
            fn () => $this->innerService->getFeaturedCourses($branchId));
    }

    public function getFacultyMembers(?int $branchId): Collection
    {
        return $this->trace('faculty members', $branchId,
            fn () => $this->innerService->getFacultyMembers($branchId));
    }

    public function getLanguages(): Collection
    {
        return $this->trace('languages', null, fn () => $this->innerService->getLanguages());
    }

    private function trace(string $what, ?int $branchId, callable $call): Collection
    {
        $scope = $branchId === null ? 'all branches' : "Branch ID: {$branchId}";
        $start = microtime(true);
        Log::info("[StudentCatalogService] Fetching {$what} for {$scope}");

        try {
            $result = $call();
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentCatalogService] Fetched {$what} for {$scope} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentCatalogService] FAILED to fetch {$what} for {$scope}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
