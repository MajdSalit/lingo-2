<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\InstituteServiceInterface;
use App\Models\Branch;
use Override;

class InstituteService implements InstituteServiceInterface
{
    #[Override]
    public function getInstituteInformation(int $branchId): Branch
    {
        return Branch::findOrFail($branchId);
    }

    #[Override]
    public function updateInstituteInformation(int $branchId, array $data): Branch
    {
        $branch = Branch::findOrFail($branchId);

        // Contract field => column: instituteName->name, mobileNumber->phone
        $branch->update([
            'name' => $data['instituteName'],
            'address' => $data['address'],
            'email' => $data['email'],
            'phone' => $data['mobileNumber'],
            'landline_number' => $data['landlineNumber'],
            'description' => $data['description'],
        ]);

        return $branch->fresh();
    }
}
