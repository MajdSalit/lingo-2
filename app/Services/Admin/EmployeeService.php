<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\EmployeeServiceInterface;
use App\Models\Employee;
use App\Models\User;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Override;

class EmployeeService implements EmployeeServiceInterface
{
    #[Override]
    public function createEmployee(array $data): bool
    {
        // 1-getting the admin who's creating the employees to get his branch id
        /** @var User $admin */
        $admin = Auth::user();
        $adminBranchId = $admin->employee?->branch_id;

        if (! $adminBranchId) {
            throw new Exception('Unauthorized: Admin is not assigned to a valid branch.');
        }

        DB::transaction(function () use ($data, $adminBranchId) {
            // creating the core user
            // NOTE: no Hash::make here — User::$casts declares 'password' => 'hashed',
            // so hashing again would double-hash and break login.
            $user = User::create([
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone_number' => $data['phone_number'],
                'password' => $data['password'],
            ]);

            // the role lives on the role_user pivot, not on a users column
            $user->roles()->attach($data['role_id']);

            // creating the employee record
            Employee::create([
                'user_id' => $user->id,
                'branch_id' => $adminBranchId,
            ]);
        });

        return true;
    }

    public function getAllStaff(): Collection
    {
        // The BelongsToBranch trait automatically adds "WHERE branch_id = ?"
        return Employee::with(['user.roles'])->get();
    }
}
