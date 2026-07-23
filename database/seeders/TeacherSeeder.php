<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherSeeder extends Seeder
{
    public function run(): void
    {

        // 18 teacher exactly!


        // teacher role id is 2 in the roles table.
        $teachers = DB::table('role_user')->where('role_id', '=', '2')->select()->pluck('user_id');

        $pivotData = [];
        foreach ($teachers as $teacher) {

            $pivotData[] = [
                'employee_id' => $teacher,
                'created_at' => now(),
                'updated_at' => now()
            ];
        }

        DB::table('teachers')->insert($pivotData);
    }
}
