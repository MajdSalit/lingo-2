<?php

namespace Database\Seeders;

use App\Enums\TreasuryLogType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One admin treasury per branch, with a spread of income and expense movements across
 * the current and previous month so the Admin dashboard's revenue figure and its
 * month-over-month percentage both have something real to read.
 */
class AdminTreasurySeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping Admin Treasury seeding.');

            return;
        }

        $now = now();

        foreach ($branches as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            if (! $employeeId) {
                continue;   // a branch with no staff cannot own a treasury
            }

            $treasuryId = DB::table('admin_treasuries')->insertGetId([
                'branch_id' => $branchId,
                'employee_id' => $employeeId,
                'name' => 'Branch Treasury',
                'balance' => 3000000,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $logs = [];

            // This month, then last month — deliberately different totals so the
            // dashboard's percentage is not a flat 0%.
            foreach ([['this', 8, 300000], ['last', 6, 250000]] as [$period, $count, $amount]) {
                for ($i = 1; $i <= $count; $i++) {
                    $at = $period === 'this'
                        ? $now->copy()->startOfMonth()->addDays($i)
                        : $now->copy()->subMonth()->startOfMonth()->addDays($i);

                    $isIncome = $i % 4 !== 0;

                    $logs[] = [
                        'branch_id' => $branchId,
                        'admin_treasury_id' => $treasuryId,
                        'employee_id' => $employeeId,
                        'transaction_type' => $isIncome
                            ? TreasuryLogType::INCOME->value
                            : TreasuryLogType::EXPENSE->value,
                        'amount' => $isIncome ? $amount : 90000,
                        'description' => $isIncome ? 'Course enrolment payment' : 'Branch operating expense',
                        'source_type' => null,
                        'source_id' => null,
                        'created_at' => $at,
                        'updated_at' => $at,
                    ];
                }
            }

            DB::table('admin_treasury_logs')->insert($logs);
        }
    }
}
