<?php

namespace App\Decorators\Admin\LibraryFileService;

use App\Interfaces\Admin\LibraryFileServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedLibraryFileService implements LibraryFileServiceInterface
{
    public function __construct(private LibraryFileServiceInterface $innerService) {}

    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator
    {
        $start = microtime(true);
        Log::info('[LibraryFileService] Fetching language files');

        try {
            $result = $this->innerService->getAllLanguagesFiles($perPage);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[LibraryFileService] Fetched language files in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[LibraryFileService] FAILED: '.$e->getMessage());
            throw $e;
        }
    }
}
