<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Area;
use Illuminate\Database\Seeder;

class BranchSeeder extends Seeder
{
    public function run(): void
    {
        // Find the specific areas
        $damascusArea = Area::where('name', 'Damascus City Center')->first();
        $alHawashArea = Area::where('name', 'Al Hawash - Wadi Al Nasara')->first();

        // Create the Branches
        if ($damascusArea) {
            Branch::firstOrCreate(
                ['name' => 'Linguaphone Damascus'],
                ['area_id' => $damascusArea->id, 'phone' => '011-1234567', 'is_active' => true]
            );
        }

        if ($alHawashArea) {
            Branch::firstOrCreate(
                ['name' => 'Linguaphone Al Hawash'],
                ['area_id' => $alHawashArea->id, 'phone' => '031-7654321', 'is_active' => true]
            );
        }
    }
}
