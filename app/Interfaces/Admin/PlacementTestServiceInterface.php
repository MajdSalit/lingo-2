<?php

namespace App\Interfaces\Admin;

use App\Models\PlacementTest;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;

interface PlacementTestServiceInterface
{
    public function getAllPaginated(int $perPage = 10): LengthAwarePaginator;

    /** @param array<string, UploadedFile|null> $files */
    public function create(array $data, array $files): PlacementTest;

    /** @param array<string, UploadedFile|null> $files */
    public function update(int $id, array $data, array $files): PlacementTest;

    public function delete(int $id): bool;
}
