<?php

namespace App\Interfaces\Admin;

use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

interface RemovedUserServiceInterface
{
    public function getAllRemovedUsersPaginated(int $perPage = 10): LengthAwarePaginator;

    public function activate(int $userId): User;
}
