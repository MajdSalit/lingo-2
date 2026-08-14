<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LevelSeeder extends Seeder
{
    public function run(): void
    {
        $levels = [
            ['name' => 'A1'],
            ['name' => 'A2'],
            ['name' => 'B1'],
            ['name' => 'B2'],
            ['name' => 'C1'],
            ['name' => 'C2'],
        ];

        DB::table('levels')->insert($levels);
    }
}
