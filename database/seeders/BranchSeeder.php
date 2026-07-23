<?php
namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BranchSeeder extends Seeder
{
    public function run(): void
    {
        $branches = ['branch-1', 'branch-2', 'branch-3', 'branch-4', 'branch-5'];

        $areas = DB::table('areas')->pluck('id');

        $B = [];
        foreach ($branches as $index => $branch) {
            $B[] = [
                'name'       => $branch,
                // Use the matching index to grab the corresponding area ID
                'area_id'    => $areas[$index], 
                'created_at' => now(),
                'updated_at' => now()
            ];
        }

        DB::table('branches')->insert($B);
    }
}
