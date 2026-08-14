<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MonthlyTeacherQuotaSeeder extends Seeder
{
    public function run(): void
    {
        // NOTE: monthly_teacher_quotas.teacher_id is constrained to `employees`,
        // not `teachers` — see the migration. Employee ids are what belong here.
        $employees = DB::table('employees')->select('id', 'branch_id')->get();

        if ($employees->isEmpty()) {
            $this->command->warn('No employees found. Skipping monthly teacher quotas.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($employees as $employee) {
            $rows[] = [
                'teacher_id' => $employee->id,
                'branch_id' => $employee->branch_id,
                'start_date' => $now->copy()->startOfMonth(),
                'hours_sum' => rand(40, 120),
                'done' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('monthly_teacher_quotas')->insert($chunk);
        }
    }
}
