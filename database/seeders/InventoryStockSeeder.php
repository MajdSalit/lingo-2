<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A stock row for every catalogue item at every location.
 *
 * The quantities are chosen so the stats blocks have something to report without any
 * workflow having run: each ordinary branch carries two low_stock and two out_of_stock
 * items, and the main warehouse carries one low_stock item so its lowStockAlerts is not
 * trivially zero.
 *
 * No supply requests, shipments or adjustments are seeded. Those are the workflow under
 * test; seeding them would mask a broken write path behind plausible read output.
 */
class InventoryStockSeeder extends Seeder
{
    /** code => [main quantity, main minimum, branch quantity, branch minimum] */
    private const QUANTITIES = [
        'MN-BK-101' => [400, 100, 35, 10],
        'MN-BK-102' => [320, 100, 12, 15],   // low_stock at every branch
        'MN-BK-103' => [180, 50, 0, 5],      // out_of_stock at every branch
        'MN-BK-201' => [40, 10, 6, 2],
        'MN-ST-101' => [600, 150, 80, 20],
        'MN-ST-102' => [500, 150, 45, 20],
        'MN-ST-103' => [250, 60, 3, 10],     // low_stock at every branch
        'MN-CR-101' => [1000, 200, 120, 50],
        'MN-CR-102' => [800, 200, 0, 25],    // out_of_stock at every branch
        'MN-EQ-101' => [3, 5, 8, 4],         // low_stock at the main warehouse
    ];

    public function run(): void
    {
        $items = DB::table('inventory_items')->pluck('id', 'code');
        $branches = DB::table('branches')->pluck('is_main_warehouse', 'id');

        if ($items->isEmpty() || $branches->isEmpty()) {
            $this->command->warn('No inventory items or branches found. Skipping inventory stock seeding.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($branches as $branchId => $isMain) {
            foreach (self::QUANTITIES as $code => [$mainQty, $mainMin, $branchQty, $branchMin]) {
                if (! isset($items[$code])) {
                    continue;
                }

                $rows[] = [
                    'inventory_item_id' => $items[$code],
                    'branch_id' => $branchId,
                    'quantity' => $isMain ? $mainQty : $branchQty,
                    'min_quantity' => $isMain ? $mainMin : $branchMin,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('inventory_stocks')->insert($chunk);
        }
    }
}
