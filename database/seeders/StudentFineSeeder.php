<?php

namespace Database\Seeders;

use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A handful of fines per branch, written the way StudentFinanceService::adjust() writes
 * them: a zero-cash FINES voucher as the audit record, and the receivable pointing at it.
 *
 * One of the three is left part-paid so the dues list, the statement and the reservation
 * block all have a partially-settled fine to exercise straight out of a fresh seed.
 */
class StudentFineSeeder extends Seeder
{
    private const REASONS = [
        ['Late return of a borrowed library book', 375000.00, 0.00],
        ['Damage to classroom equipment', 500000.00, 200000.00],
        ['Repeated late cancellation of booked sessions', 250000.00, 250000.00],
    ];

    public function run(): void
    {
        $now = now();
        $rows = [];

        // Every id is read, never assumed: MySQL does not roll AUTO_INCREMENT back, so a
        // hardcoded 'branch_id' => 1 breaks the second run of migrate:fresh --seed.
        foreach (DB::table('branches')->pluck('id') as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');
            $treasuryId = DB::table('main_treasuries')->where('branch_id', $branchId)->value('id');

            if (! $employeeId || ! $treasuryId) {
                continue;   // a branch with no staff or no drawer cannot levy a fine
            }

            $enrolments = DB::table('student_course')
                ->where('branch_id', $branchId)
                ->whereNull('withdrawn_at')
                ->limit(count(self::REASONS))
                ->pluck('id');

            foreach ($enrolments as $index => $enrolmentId) {
                [$reason, $amount, $paid] = self::REASONS[$index];

                // The levy voucher: both cash legs at zero, because nothing crossed the
                // counter — exactly what adjust() writes.
                $logId = DB::table('main_treasury_logs')->insertGetId([
                    'branch_id' => $branchId,
                    'treasury_id' => $treasuryId,
                    'employee_id' => $employeeId,
                    'transaction_type' => TreasuryLogType::INCOME->value,
                    'amount' => 0,
                    'paid_usd' => 0,
                    'paid_syp_new' => 0,
                    'category' => TreasuryCategory::FINES->value,
                    'title' => 'Fine applied',
                    'description' => $reason,
                    'source_type' => 'student_course',
                    'source_id' => $enrolmentId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $rows[] = [
                    'branch_id' => $branchId,
                    'student_course_id' => $enrolmentId,
                    'treasury_log_id' => $logId,
                    'amount' => $amount,
                    'paid_amount' => $paid,
                    'reason' => $reason,
                    'issued_by' => $employeeId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows === []) {
            $this->command->warn('No eligible enrolments found. Skipping student fines.');

            return;
        }

        DB::table('student_fines')->insert($rows);
    }
}
