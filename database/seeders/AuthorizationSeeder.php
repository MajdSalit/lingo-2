<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;


class AuthorizationSeeder extends Seeder
{

    public function run(): void
    {
        $Perm1 = Permission::create(['name' => 'permission-1']);
        $Perm2 = Permission::create(['name' => 'permission-2']);
        $Perm3 = Permission::create(['name' => 'permission-3']);
        $Perm4 = Permission::create(['name' => 'permission-4']);
        $Perm5 = Permission::create(['name' => 'permission-5']);
        $Perm6 = Permission::create(['name' => 'permission-6']);
        $Perm7 = Permission::create(['name' => 'permission-7']);
        $Perm8 = Permission::create(['name' => 'permission-8']);
        $Perm9 = Permission::create(['name' => 'permission-9']);
        $Perm10 = Permission::create(['name' => 'permission-10']);



        // 2. Create the Roles
        $adminRole = Role::create(['name' => 'Admin']);
        $teacherRole = Role::create(['name' => 'Teacher']);
        $studentRole = Role::create(['name' => 'Student']);
        $secretaryRole = Role::create(['name' => 'Secretary']);
        $accountantRole = Role::create(['name' => 'Accountant']);

        $adminRole->permissions()->sync([$Perm1->id, $Perm2->id]);
        $teacherRole->permissions()->sync([$Perm3->id, $Perm4->id]);
        $studentRole->permissions()->sync([$Perm5->id, $Perm6->id]);
        $secretaryRole->permissions()->sync([$Perm7->id, $Perm8->id]);
        $accountantRole->permissions()->sync([$Perm9->id, $Perm10->id]);

        $users = DB::table('users')->select()->get();

        $pivotData = [];
        foreach ($users as $index => $user) {
            if ($index === 0) {
                $roleId = $adminRole->id;
            } elseif ($index == 1) {
                $roleId = $accountantRole->id;
            } elseif ($index == 2) {
                $roleId = $secretaryRole->id;
            } elseif ($index > 2 && $index <= 20) {
                $roleId = $teacherRole->id;
            } else {
                $roleId = $studentRole->id;
            }

            $pivotData[] = [
                'user_id' => $user->id,
                'role_id' => $roleId,
            ];
        }

        DB::table('role_user')->insert($pivotData);
    }
}
