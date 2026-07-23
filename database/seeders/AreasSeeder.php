<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AreasSeeder extends Seeder
{
    public function run(): void
    {
        $areas = ['area-1', 'are-2', 'area-3', 'area-4', 'area-5'];
        $govs = DB::table('governorates')->pluck('id');

        $A = [];
        
        foreach ($govs as $index => $gov) {
            
            // Use the null coalescing operator (??) as a fallback 
            // just in case there are more governorates than areas in your array
            $areaName = $areas[$index] ?? 'Default Area ' . ($index + 1);

            $A[] = [
                'name'           => $areaName,
                'governorate_id' => $gov,
                'created_at'     => now(),
                'updated_at'     => now()
            ];
        }


        DB::table('areas')->insert($A);
    }
}
