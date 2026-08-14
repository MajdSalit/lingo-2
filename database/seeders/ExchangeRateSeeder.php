<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * ExchangeRateService::currentRate() falls back to 1.0 when this table is empty, so an
 * unseeded dev database would silently price every USD conversion at parity. The rows
 * ARE the history (see the ExchangeRate model), oldest first, ending at 15000 — the
 * rate the API contract's examples and the Task-4 tests assume.
 */
class ExchangeRateSeeder extends Seeder
{
    public function run(): void
    {
        // updated_by is nullable, and this table being non-empty is the part that
        // actually matters (see class docblock) — so seed the rates even if no
        // employee can be found, rather than skipping the table entirely.
        $updatedBy = DB::table('employees')->inRandomOrder()->value('id');

        $now = now();

        DB::table('exchange_rates')->insert([
            [
                'syp_new_rate' => 12800.00,
                'notes' => 'Initial recorded rate.',
                'updated_by' => $updatedBy,
                'created_at' => $now->copy()->subMonths(3),
                'updated_at' => $now->copy()->subMonths(3),
            ],
            [
                'syp_new_rate' => 14100.00,
                'notes' => 'Quarterly adjustment.',
                'updated_by' => $updatedBy,
                'created_at' => $now->copy()->subMonth(),
                'updated_at' => $now->copy()->subMonth(),
            ],
            [
                'syp_new_rate' => 15000.00,
                'notes' => 'Current rate.',
                'updated_by' => $updatedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }
}
