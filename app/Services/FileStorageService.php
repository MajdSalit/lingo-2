<?php

namespace App\Services;

use App\Interfaces\FileStorageServiceInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Override;

class FileStorageService implements FileStorageServiceInterface
{
    #[Override]
    public function store(UploadedFile $file, string $folder): string
    {
        // A UUID name keeps two uploads of the same original filename from colliding
        $name = Str::uuid().'.'.$file->getClientOriginalExtension();
        $path = $file->storeAs($folder, $name, 'public');

        return Storage::disk('public')->url($path);
    }

    #[Override]
    public function delete(string $url): bool
    {
        // Rows store a public URL, but the disk works in relative paths
        $path = ltrim(str_replace('/storage/', '', parse_url($url, PHP_URL_PATH) ?? ''), '/');

        if ($path === '' || ! Storage::disk('public')->exists($path)) {
            return false;
        }

        return Storage::disk('public')->delete($path);
    }
}
