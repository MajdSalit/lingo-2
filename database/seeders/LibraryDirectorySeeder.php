<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LibraryDirectorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        // Best Practice: Dynamically fetch the first available branch ID to prevent foreign key crashes.
        // If no branches exist, it defaults to 1.
        $branchId = DB::table('branches')->value('id') ?? 1;

        DB::table('library_directories')->insert([
            [
                'branch_id' => $branchId,
                'name' => 'Grammar Resources',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'branch_id' => $branchId,
                'name' => 'Vocabulary Lists',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'branch_id' => $branchId,
                'name' => 'Practice Exams',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }
}
