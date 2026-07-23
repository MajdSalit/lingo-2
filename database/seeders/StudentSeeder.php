<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StudentSeeder extends Seeder
{
    public function run(): void
    {
        // 
        $students = DB::table('role_user')->where('role_id', '=', '3')->select()->pluck('user_id');
        $data = $this->GenerateStudentCode($students);

        DB::table('students')->insert($data);
    }
    private function GenerateStudentCode(Collection $userIds): array
    {

        $insertData = [];

        $year = now()->format('Y');
        $counter = 1;

        foreach ($userIds as $id) {

            $studentCode = sprintf('ST-%s-%03d', $year, $counter);

            $insertData[] = [
                'user_id' => $id,
                'student_code' => $studentCode,
                'residence_area_id' => 1,
                'created_at' => now(),
                'updated_at' => now()
            ];
            $counter++;
        }


        return $insertData;
    }
}
