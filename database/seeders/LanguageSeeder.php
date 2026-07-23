<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LanguageSeeder extends Seeder
{

    public function run(): void
    {

        $languages = [

            ['name' => 'English'],
            ['name' => 'German'],
            ['name' => 'French']

        ];

        DB::table('languages')->insert($languages);
    }
}
