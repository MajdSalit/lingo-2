<?php

namespace Database\Seeders;

use App\Models\Governorate;
use App\Models\Area;
use Illuminate\Database\Seeder;

class LocationSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create Governorates
        $damascus = Governorate::firstOrCreate(['name' => 'Damascus']);
        $homs = Governorate::firstOrCreate(['name' => 'Homs']);

        // 2. Create Areas linked to those Governorates
        Area::firstOrCreate([
            'governorate_id' => $damascus->id,
            'name' => 'Damascus City Center'
        ]);

        Area::firstOrCreate([
            'governorate_id' => $homs->id,
            'name' => 'Al Hawash - Wadi Al Nasara'
        ]);
        
        Area::firstOrCreate([
            'governorate_id' => $homs->id,
            'name' => 'Homs City'
        ]);
    }
}
