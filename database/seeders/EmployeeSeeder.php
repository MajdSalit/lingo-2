<?php
namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmployeeSeeder extends Seeder
{
    public function run(): void
    {

        $users = DB::table('users')->pluck('id');
        $branch = 1;

        $employees  = [];
        foreach ($users as $user) {

            $employees[] = [
                'user_id' => $user,
                'branch_id' => $branch
            ];
        }

        DB::table('employees')->insert($employees);
    }
}
