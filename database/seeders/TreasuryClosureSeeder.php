<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One closure per existing main treasury (currently one per branch, since TreasurySeeder
 * only opens a treasury for a branch that already has staff). Every row gets a small,
 * non-zero discrepancy on purpose: Task 10's reports need at least one real mismatch to
 * count, and a seeder that always closes exact would be the least realistic case.
 */
class TreasuryClosureSeeder extends Seeder
{
    public function run(): void
    {
        $treasuries = DB::table('main_treasuries')->get();

        if ($treasuries->isEmpty()) {
            $this->command->warn('No treasuries found. Skipping Treasury Closure seeding.');

            return;
        }

        $closureDate = now()->subDay()->toDateString();
        $now = now();

        // Cycle of plausible over/under counts; deliberately never 0.
        $variances = [-4500.00, 3200.00, -1800.00, 6000.00];

        $rows = [];
        foreach ($treasuries as $index => $treasury) {
            $expected = 5000000.00;
            $discrepancy = $variances[$index % count($variances)];
            $actual = $expected + $discrepancy;

            $rows[] = [
                'branch_id' => $treasury->branch_id,
                // treasury_id + closure_date is unique; one row per treasury here
                // guarantees that regardless of how many treasuries exist.
                'treasury_id' => $treasury->id,
                'employee_id' => $treasury->employee_id,
                'closure_date' => $closureDate,
                'expected_syp_new' => $expected,
                'actual_syp_new' => $actual,
                'discrepancy' => $discrepancy,
                'notes' => $discrepancy < 0
                    ? 'Drawer short at end-of-day count.'
                    : 'Drawer over at end-of-day count.',
                'is_locked' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('treasury_closures')->insert($rows);
    }
}
