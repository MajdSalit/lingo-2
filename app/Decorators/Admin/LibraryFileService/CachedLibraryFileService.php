<?php

namespace App\Decorators\Admin\LibraryFileService;

use App\Interfaces\Admin\LibraryFileServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedLibraryFileService implements LibraryFileServiceInterface
{
    public function __construct(private LibraryFileServiceInterface $innerService) {}

    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator
    {
        // No write methods on this service, so a plain per-page key needs no invalidation
        $page = request()->integer('page', 1);

        return Cache::remember("library_files_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->getAllLanguagesFiles($perPage));
    }
}
