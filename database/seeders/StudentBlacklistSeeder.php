<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentBlacklistSeeder extends Seeder
{
    public function run(): void
    {
        $adminId = DB::table('employees')->value('id');
        $students = DB::table('students')->pluck('id');

        if (! $adminId || $students->isEmpty()) {
            $this->command->warn('No employees or students found. Skipping blacklists.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($students->take(5) as $studentId) {
            $rows[] = [
                'student_id' => $studentId,
                'admin_id' => $adminId,
                'reason' => 'Repeated non-payment after three reminders.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('student_blacklists')->insert($rows);
    }
}
