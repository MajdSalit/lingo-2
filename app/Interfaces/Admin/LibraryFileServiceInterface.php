<?php

namespace App\Interfaces\Admin;

use Illuminate\Pagination\LengthAwarePaginator;

interface LibraryFileServiceInterface
{
    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator;
}
