<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GovernoratesSeeder extends Seeder
{
    public function run(): void
    {

        $govs = [
            ['name' => 'Damascus'],
            ['name' => 'Homs'],
            ['name' => 'Aleppo'],
            ['name' => 'Al-Sweda'],
            ['name' => 'Tartous'],
        ];

        DB::table('governorates')->insert($govs);
    }
}
