<?php

namespace Database\Seeders;

use App\Enums\PayrollApprovalStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One payroll period per branch for the current month and the one before it.
 *
 * The current month is left at `pending_approval`, matching the status PayrollSeeder
 * gives every payslip it writes: that is where the ladder is actionable, so approve,
 * reject and the funds flow can all be exercised straight out of a fresh seed — and,
 * because it is not `funds_received`, so can the 409 that POST /payroll/records/{id}/pay
 * owes before the money has landed (spec §2.6).
 *
 * The previous month is `paid`, so the list has a finished period to show and a terminal
 * state that refuses every transition.
 */
class PayrollPeriodSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $previous = $now->copy()->subMonthNoOverflow();
        $rows = [];

        foreach (DB::table('branches')->pluck('id') as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            if (! $employeeId) {
                continue;   // nobody to have submitted or approved it
            }

            // unique(branch_id, month, year) — one row per branch-month, which is the
            // whole point of the table.
            $rows[] = [
                'branch_id' => $branchId,
                'month' => (int) $previous->format('n'),
                'year' => (int) $previous->format('Y'),
                'approval_status' => PayrollApprovalStatus::PAID->value,
                'rejection_reason' => null,
                'requested_amount_syp_new' => 8500000.00,
                'transferred_amount_syp_new' => 8500000.00,
                'submitted_by' => $employeeId,
                'approved_by' => $employeeId,
                'funds_confirmed_by' => $employeeId,
                'submitted_at' => $previous->copy()->endOfMonth(),
                'approved_at' => $previous->copy()->endOfMonth()->addDay(),
                'funds_requested_at' => $previous->copy()->endOfMonth()->addDay(),
                'funds_sent_at' => $previous->copy()->endOfMonth()->addDays(2),
                'funds_received_at' => $previous->copy()->endOfMonth()->addDays(3),
                'created_at' => $previous->copy()->startOfMonth(),
                'updated_at' => $now,
            ];

            $rows[] = [
                'branch_id' => $branchId,
                'month' => (int) $now->format('n'),
                'year' => (int) $now->format('Y'),
                'approval_status' => PayrollApprovalStatus::PENDING_APPROVAL->value,
                'rejection_reason' => null,
                'requested_amount_syp_new' => 0,
                'transferred_amount_syp_new' => 0,
                'submitted_by' => $employeeId,
                'approved_by' => null,
                'funds_confirmed_by' => null,
                'submitted_at' => $now,
                'approved_at' => null,
                'funds_requested_at' => null,
                'funds_sent_at' => null,
                'funds_received_at' => null,
                'created_at' => $now->copy()->startOfMonth(),
                'updated_at' => $now,
            ];
        }

        if ($rows === []) {
            $this->command->warn('No branches with staff found. Skipping payroll periods.');

            return;
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('payroll_periods')->insert($chunk);
        }
    }
}
