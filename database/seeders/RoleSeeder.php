<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'Super Admin', 'is_core' => true],
            ['name' => 'Branch Manager', 'is_core' => true],
            ['name' => 'Receptionist', 'is_core' => true],
            ['name' => 'Teacher', 'is_core' => true],
            ['name' => 'Student', 'is_core' => true],
        ];

        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role['name']], $role);
        }
    }
}
