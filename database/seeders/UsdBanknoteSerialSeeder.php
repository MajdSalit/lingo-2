<?php

namespace Database\Seeders;

use App\Enums\TreasuryLogType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A handful of $100 serials attached to existing income-type treasury logs, standing in
 * for the cash a cashier actually counted and recorded serials for on deposit.
 */
class UsdBanknoteSerialSeeder extends Seeder
{
    public function run(): void
    {
        $logIds = DB::table('main_treasury_logs')
            ->where('transaction_type', TreasuryLogType::INCOME->value)
            ->pluck('id');

        if ($logIds->isEmpty()) {
            $this->command->warn('No income treasury logs found. Skipping USD banknote serial seeding.');

            return;
        }

        $studentIds = DB::table('students')->pluck('id');
        $letters = ['L', 'B', 'F', 'G', 'K'];
        $now = now();
        $rows = [];

        foreach ($logIds->take(5)->values() as $index => $logId) {
            $rows[] = [
                'treasury_log_id' => $logId,
                // Roughly half tied back to the paying student, half anonymous cash —
                // both are real cases a cashier hits.
                'student_id' => ($index % 2 === 0 && $studentIds->isNotEmpty())
                    ? $studentIds[$index % $studentIds->count()]
                    : null,
                'serial_number' => $letters[$index % count($letters)].sprintf('%08d', 40200000 + $index).'A',
                'denomination' => 100.00,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('usd_banknote_serials')->insert($rows);
    }
}
