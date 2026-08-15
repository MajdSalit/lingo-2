<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The catalogue, plus the one thing that cannot be set through the API: which branch is
 * the main warehouse.
 *
 * Two items are returnable so activeLoansCount and due_back_at are exercisable straight
 * out of a fresh seed. Quantities live in InventoryStockSeeder, which keys off these
 * codes.
 */
class InventoryItemSeeder extends Seeder
{
    /** [code, title, category, unit_cost_usd, unit_price_usd, is_returnable] */
    private const ITEMS = [
        ['MN-BK-101', 'كتاب اللغة الإنجليزية - المستوى الأول', 'كتب دراسية', 12.00, 20.00, false],
        ['MN-BK-102', 'كتاب اللغة الإنجليزية - المستوى الثاني', 'كتب دراسية', 12.00, 20.00, false],
        ['MN-BK-103', 'كتاب اللغة الفرنسية - المستوى الأول', 'كتب دراسية', 14.00, 22.00, false],
        ['MN-BK-201', 'قاموس أكسفورد المرجعي', 'كتب دراسية', 35.00, null, true],
        ['MN-ST-101', 'دفتر تدريبات', 'قرطاسية', 1.50, 3.00, false],
        ['MN-ST-102', 'علبة أقلام حبر', 'قرطاسية', 2.00, 4.00, false],
        ['MN-ST-103', 'حقيبة الطالب', 'قرطاسية', 6.00, 10.00, false],
        ['MN-CR-101', 'شهادة إتمام دورة', 'شهادات', 0.75, 5.00, false],
        ['MN-CR-102', 'شهادة حضور', 'شهادات', 0.50, 3.00, false],
        ['MN-EQ-101', 'سماعة رأس للمختبر اللغوي', 'أجهزة', 18.00, null, true],
    ];

    public function run(): void
    {
        // Read the id rather than assuming 1: MySQL does not roll AUTO_INCREMENT back, so
        // a hardcoded branch id breaks the second run of migrate:fresh --seed.
        $mainBranchId = DB::table('branches')->orderBy('id')->value('id');

        if (! $mainBranchId) {
            $this->command->warn('No branches found. Skipping inventory catalogue seeding.');

            return;
        }

        // Exactly one main warehouse — the unique stock index and every derived
        // transfer_type depend on it, and no endpoint can set this flag.
        DB::table('branches')->update(['is_main_warehouse' => false]);
        DB::table('branches')->where('id', $mainBranchId)->update(['is_main_warehouse' => true]);

        $now = now();
        $rows = [];

        foreach (self::ITEMS as [$code, $title, $category, $cost, $price, $returnable]) {
            $rows[] = [
                'code' => $code,
                'title' => $title,
                'category' => $category,
                'unit_cost_usd' => $cost,
                'unit_price_usd' => $price,
                'is_returnable' => $returnable,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('inventory_items')->insert($rows);
    }
}
