<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StudentSeeder extends Seeder
{
    public function run(): void
    {
        // Looked up by NAME, not by a hardcoded id: roles are created with Role::create(),
        // and MySQL does not roll back auto-increment, so on a second seed within the
        // same connection the Student role is no longer id 3.
        $studentRoleId = DB::table('roles')->where('name', 'Student')->value('id');

        $students = $studentRoleId
            ? DB::table('role_user')->where('role_id', $studentRoleId)->pluck('user_id')
            : collect();

        // Fail-safe: Prevent silent 0ms executions
        if ($students->isEmpty()) {
            $this->command->warn('No users found with the Student role. Skipping Student seeding.');

            return;
        }

        $data = $this->GenerateStudentCode($students);
        DB::table('students')->insert($data);
    }

    private function GenerateStudentCode(Collection $userIds): array
    {
        $insertData = [];
        $year = now()->format('Y');
        $counter = 1;
        $now = now(); // Optimization: Evaluate time once

        // Was hardcoded to 1. MySQL does not roll back auto-increment, so on a second
        // seed within the same connection area 1 no longer exists.
        $areaId = DB::table('areas')->value('id');

        foreach ($userIds as $id) {
            // student_code is unique() — the row id keeps it unique across re-seeds.
            $studentCode = sprintf('ST-%s-%03d-%d', $year, $counter, $id);

            $insertData[] = [
                'user_id' => $id,
                'student_code' => $studentCode,
                'residence_area_id' => $areaId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $counter++;
        }

        return $insertData;
    }
}
