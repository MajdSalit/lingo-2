<?php

namespace Database\Seeders;

use App\Enums\PayrollAdvanceStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A few advances per branch that actually has staff, split across employees and
 * teachers (never both on one row — see the migration comment) and cycled through
 * every PayrollAdvanceStatus case. At least three targets are generated per populated
 * branch even when it has no teachers, so all three statuses appear regardless of how
 * many branches currently have staff (today, in practice, only one does).
 */
class PayrollAdvanceSeeder extends Seeder
{
    private const REASONS = [
        "Advance against next month's salary.",
        'Emergency family expense.',
        'Requested ahead of travel.',
    ];

    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping Payroll Advance seeding.');

            return;
        }

        $statuses = PayrollAdvanceStatus::cases();
        $now = now();
        $rows = [];
        $cycle = 0;

        foreach ($branches as $branchId) {
            $employeeIds = DB::table('employees')->where('branch_id', $branchId)->pluck('id')->values();

            if ($employeeIds->isEmpty()) {
                continue;   // a branch with no staff cannot request or receive an advance
            }

            $requestedBy = $employeeIds->first();
            $actionedBy = $employeeIds->get(1) ?? $requestedBy;
            $middle = $employeeIds->get(1) ?? $employeeIds->first();

            // teachers has no branch_id of its own; it reaches one through employees.
            $teacherIds = DB::table('teachers')
                ->join('employees', 'teachers.employee_id', '=', 'employees.id')
                ->where('employees.branch_id', $branchId)
                ->pluck('teachers.id');

            $targets = [
                ['employee_id' => $employeeIds->first(), 'teacher_id' => null],
                ['employee_id' => $middle, 'teacher_id' => null],
                ['employee_id' => $employeeIds->last(), 'teacher_id' => null],
            ];
            foreach ($teacherIds->take(2) as $teacherId) {
                $targets[] = ['employee_id' => null, 'teacher_id' => $teacherId];
            }

            foreach ($targets as $target) {
                $status = $statuses[$cycle % count($statuses)];
                $isActioned = $status !== PayrollAdvanceStatus::PENDING;

                $rows[] = [
                    'branch_id' => $branchId,
                    'employee_id' => $target['employee_id'],
                    'teacher_id' => $target['teacher_id'],
                    'amount' => 50000.00 + ($cycle * 10000),
                    'reason' => self::REASONS[$cycle % count(self::REASONS)],
                    'status' => $status->value,
                    'requested_by' => $requestedBy,
                    'actioned_by' => $isActioned ? $actionedBy : null,
                    'actioned_at' => $isActioned ? $now->copy()->subDays(2) : null,
                    'created_at' => $now->copy()->subDays(5),
                    'updated_at' => $now,
                ];

                $cycle++;
            }
        }

        if (empty($rows)) {
            $this->command->warn('No employees found. Skipping Payroll Advance seeding.');

            return;
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('payroll_advances')->insert($chunk);
        }
    }
}
