<?php

namespace Database\Seeders;

use App\Enums\RegistrationReceiptStatus;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The collection queue, so GET /registration/receipts has something to return out of a
 * fresh seed.
 *
 * Only the read side is seeded. The collected row carries a real COURSE_FEES voucher
 * rather than a null treasury_log_id, because a collected receipt with no voucher behind
 * it is a state the API can never produce and would let a broken collect() look right.
 */
class RegistrationReceiptSeeder extends Seeder
{
    /** [total USD, required now USD, status, due in days (null = none)] */
    private const RECEIPTS = [
        [400.00, 150.00, RegistrationReceiptStatus::PENDING, 14],
        [260.00, 260.00, RegistrationReceiptStatus::PENDING, null],
        [520.00, 200.00, RegistrationReceiptStatus::COLLECTED, 30],
    ];

    public function run(): void
    {
        $now = now();
        $sequence = 0;

        // Every id is read, never assumed: MySQL does not roll AUTO_INCREMENT back, so a
        // hardcoded 'branch_id' => 1 breaks the second run of migrate:fresh --seed.
        foreach (DB::table('branches')->pluck('id') as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');
            $treasuryId = DB::table('main_treasuries')->where('branch_id', $branchId)->value('id');

            if (! $employeeId || ! $treasuryId) {
                continue;   // a branch with no staff or no drawer cannot take money
            }

            $enrolments = DB::table('student_course')
                ->where('branch_id', $branchId)
                ->whereNull('withdrawn_at')
                ->orderByDesc('id')
                ->limit(count(self::RECEIPTS))
                ->pluck('id');

            foreach ($enrolments as $index => $enrolmentId) {
                [$total, $requiredNow, $status, $dueInDays] = self::RECEIPTS[$index];
                $collected = $status === RegistrationReceiptStatus::COLLECTED;

                $logId = null;
                if ($collected) {
                    $logId = DB::table('main_treasury_logs')->insertGetId([
                        'branch_id' => $branchId,
                        'treasury_id' => $treasuryId,
                        'employee_id' => $employeeId,
                        'transaction_type' => TreasuryLogType::INCOME->value,
                        // The USD leg only: the whole instalment was taken in dollars,
                        // so `amount` — the SYP-new-equivalent total — stays 0 rather
                        // than inventing a rate the seed never applied.
                        'amount' => 0,
                        'paid_usd' => $requiredNow,
                        'paid_syp_new' => 0,
                        'category' => TreasuryCategory::COURSE_FEES->value,
                        'title' => 'Registration instalment',
                        'description' => 'Registration instalment collected at the counter',
                        'source_type' => 'student_course',
                        'source_id' => $enrolmentId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                DB::table('registration_receipts')->insert([
                    // 'REC-2026-101' upward. The service generates the code from the row
                    // id after insert; the seed only has to keep the column unique.
                    'code' => 'REC-'.$now->format('Y').'-'.(101 + $sequence++),
                    'branch_id' => $branchId,
                    'student_course_id' => $enrolmentId,
                    'total_amount_usd' => $total,
                    'required_now_usd' => $requiredNow,
                    'paid_amount_usd' => $collected ? $requiredNow : 0,
                    'next_due_date' => $dueInDays === null ? null : $now->copy()->addDays($dueInDays)->toDateString(),
                    'status' => $status->value,
                    'notes' => null,
                    'treasury_log_id' => $logId,
                    'collected_by' => $collected ? $employeeId : null,
                    'collected_at' => $collected ? $now : null,
                    'created_at' => $now->copy()->subDays(3),
                    'updated_at' => $now,
                ]);
            }
        }

        if ($sequence === 0) {
            $this->command->warn('No eligible enrolments found. Skipping registration receipts.');
        }
    }
}
