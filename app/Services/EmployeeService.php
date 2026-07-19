<?php

namespace App\Services;

use App\Interfaces\EmployeeServiceInterface;
use App\Models\User;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Exception;
use Override;

class EmployeeService implements EmployeeServiceInterface{
    #[Override]
    public function createEmployee(array $data): bool
    {
        //1-getting the admin who's creating the employees to get his branch id
        /** @var \App\Models\User $admin */
        $admin=Auth::user();
        $adminBranchId=$admin->employee?->branch_id;

        if(!$adminBranchId){
            throw new Exception("Unauthorized: Admin is not assigned to a valid branch.");
        }

        DB::beginTransaction(function () use($data,$adminBranchId) {
            //creating the core user
            $user = User::create([
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'],
                'last_name' => $data['last_name'],
                'user_name' => $data['user_name'],
                'email' => $data['email'],
                'phone_number' => $data['phone_number'],
                'password' => Hash::make($data['password']),
                'role_id' => $data['role_id'],
            ]);

            //creating the employee record
            Employee::create([
                'user_id' => $user->id,
                'branch_id' => $adminBranchId, 
            ]);
        });

        return true;
    }
}