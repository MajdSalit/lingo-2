<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PayrollSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $month = (int) $now->format('n');
        $year = (int) $now->format('Y');

        $employees = DB::table('employees')->select('id', 'branch_id')->get();
        $rows = [];

        // unique(['employee_id','month','year']) — one row per employee per period.
        foreach ($employees as $employee) {
            $base = 500000;
            $commission = 75000;
            $deduction = 25000;

            $rows[] = [
                'branch_id' => $employee->branch_id,
                'employee_id' => $employee->id,
                'month' => $month,
                'year' => $year,
                'base_salary' => $base,
                'total_commissions' => $commission,
                'total_deductions' => $deduction,
                'net_pay' => $base + $commission - $deduction,
                // PayrollService hides drafts from admins, so seed something visible.
                'status' => 'pending_approval',
                'pdf_file_path' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('employee_payrolls')->insert($chunk);
        }

        // `teachers` has no branch_id; teacher_courses does.
        $teacherBranches = DB::table('teacher_courses')
            ->select('teacher_id', 'branch_id')->distinct()->get()
            ->unique('teacher_id');

        $teacherRows = [];
        foreach ($teacherBranches as $teacher) {
            $gross = 400000;

            $teacherRows[] = [
                'branch_id' => $teacher->branch_id,
                'teacher_id' => $teacher->teacher_id,
                'month' => $month,
                'year' => $year,
                'start_date' => $now->copy()->startOfMonth()->toDateString(),
                'end_date' => $now->copy()->endOfMonth()->toDateString(),
                'total_singular_sessions' => 12,
                'total_plural_sessions' => 30,
                'gross_salary' => $gross,
                'previous_month_remainder' => 0,
                'bonus' => 20000,
                'advance_amount' => 0,
                'deductions' => 15000,
                'net_salary' => $gross + 20000 - 15000,
                'status' => 'pending_approval',
                'pdf_file_path' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($teacherRows, 500) as $chunk) {
            DB::table('teacher_payrolls')->insert($chunk);
        }
    }
}
