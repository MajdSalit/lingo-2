<?php

namespace Database\Seeders;

use App\Enums\TreasuryLogType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TreasurySeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');
        $now = now();

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping Treasury seeding.');

            return;
        }

        foreach ($branches as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            if (! $employeeId) {
                continue;   // a branch with no staff cannot own a treasury
            }

            $treasuryId = DB::table('main_treasuries')->insertGetId([
                'branch_id' => $branchId,
                'employee_id' => $employeeId,
                'name' => 'Main Treasury',
                'balance' => 5000000,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $logs = [];
            for ($i = 1; $i <= 10; $i++) {
                $isIncome = $i % 3 !== 0;
                $logs[] = [
                    'transaction_type' => $isIncome
                        ? TreasuryLogType::INCOME->value
                        : TreasuryLogType::EXPENSE->value,
                    'branch_id' => $branchId,
                    'treasury_id' => $treasuryId,
                    'employee_id' => $employeeId,
                    'amount' => $isIncome ? 250000 : 80000,
                    'description' => $isIncome ? 'Course payment received' : 'Operating expense',
                    'source_type' => null,
                    'source_id' => null,
                    'created_at' => $now->copy()->subDays($i),
                    'updated_at' => $now,
                ];
            }
            DB::table('main_treasury_logs')->insert($logs);
        }

        $ledgers = [];
        foreach (DB::table('employees')->pluck('id') as $employeeId) {
            $ledgers[] = [
                'employee_id' => $employeeId,
                'amount' => 15000,
                'description' => 'Enrolment commission',
                'source_type' => null,
                'source_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($ledgers, 500) as $chunk) {
            DB::table('employee_ledgers')->insert($chunk);
        }
    }
}
