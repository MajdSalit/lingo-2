<?php

namespace App\Interfaces;

use Illuminate\Http\UploadedFile;

interface FileStorageServiceInterface
{
    public function store(UploadedFile $file, string $folder): string;

    public function delete(string $url): bool;
}
