<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmployeeSeeder extends Seeder
{
    public function run(): void
    {
        $users = DB::table('users')->pluck('id');

        // Was hardcoded to 1. MySQL does not roll back auto-increment, so on a second
        // seed within the same connection (RefreshDatabase) branch 1 no longer exists
        // and every insert failed on the foreign key.
        $branch = DB::table('branches')->value('id');

        if ($users->isEmpty() || ! $branch) {
            $this->command->warn('No users or branches found. Skipping Employee seeding.');

            return;
        }

        $employees = [];
        foreach ($users as $user) {
            $employees[] = [
                'user_id' => $user,
                'branch_id' => $branch,
            ];
        }

        foreach (array_chunk($employees, 500) as $chunk) {
            DB::table('employees')->insert($chunk);
        }
    }
}
