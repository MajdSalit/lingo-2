<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\LibraryFileServiceInterface;
use App\Models\LibraryFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

class LibraryFileService implements LibraryFileServiceInterface
{
    #[Override]
    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator
    {
        // Eager load the language to avoid N+1 when the Resource reads $file->language->name
        return LibraryFile::with('language')->latest()->paginate($perPage);
    }
}
