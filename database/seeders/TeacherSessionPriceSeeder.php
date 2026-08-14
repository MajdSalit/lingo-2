<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherSessionPriceSeeder extends Seeder
{
    public function run(): void
    {
        $teacherBranches = DB::table('teacher_courses')
            ->select('teacher_id', 'branch_id')->distinct()->get()
            ->unique('teacher_id');

        if ($teacherBranches->isEmpty()) {
            $this->command->warn('No teacher_courses found. Skipping session prices.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($teacherBranches as $teacher) {
            $rows[] = [
                'branch_id' => $teacher->branch_id,
                'teacher_id' => $teacher->teacher_id,
                'plural_session_price' => 12000,
                'dual_session_price' => 20000,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('teacher_session_prices')->insert($chunk);
        }
    }
}
