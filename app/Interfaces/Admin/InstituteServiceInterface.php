<?php

namespace App\Interfaces\Admin;

use App\Models\Branch;

interface InstituteServiceInterface
{
    public function getInstituteInformation(int $branchId): Branch;

    public function updateInstituteInformation(int $branchId, array $data): Branch;
}
