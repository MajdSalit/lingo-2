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
                'name' => $branch,
                // Use the matching index to grab the corresponding area ID
                'area_id' => $areas[$index],
                // Institute details surfaced by the Settings > Institute Information endpoints
                'phone' => '+963 123 456 78'.$index,
                'email' => "branch{$index}@linguaphone.com",
                'landline_number' => '1234 567'.$index,
                'address' => 'Damascus, Branch '.($index + 1),
                'description' => 'Linguaphone language institute, branch '.($index + 1).'.',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('branches')->insert($B);
    }
}
