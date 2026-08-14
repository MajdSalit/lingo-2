<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class InstituteFinancialPolicySeeder extends Seeder
{
    public function run(): void
    {
        // branch_id is unique(), and MySQL does not roll AUTO_INCREMENT back, so the ids
        // are read rather than assumed. Hardcoding 'branch_id' => 1 would break the
        // second run of migrate:fresh --seed.
        $branchIds = DB::table('branches')->pluck('id');

        if ($branchIds->isEmpty()) {
            $this->command->warn('No branches found. Skipping financial policies.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($branchIds as $branchId) {
            $rows[] = [
                'branch_id' => $branchId,
                'block_unpaid_reservations' => true,
                'unpaid_session_allowance' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('institute_financial_policies')->insert($rows);
    }
}
