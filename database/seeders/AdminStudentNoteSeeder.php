<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AdminStudentNoteSeeder extends Seeder
{
    public function run(): void
    {
        // admin_id is constrained to `employees`, not `users`.
        $adminId = DB::table('employees')->value('id');
        $students = DB::table('students')->pluck('id');

        if (! $adminId || $students->isEmpty()) {
            $this->command->warn('No employees or students found. Skipping admin notes.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($students->take(60) as $studentId) {
            $rows[] = [
                'admin_id' => $adminId,
                'student_id' => $studentId,
                'description' => 'Student requested a schedule change for the evening group.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('admin_student_notes')->insert($rows);
    }
}
