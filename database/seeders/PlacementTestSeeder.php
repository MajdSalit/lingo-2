<?php

namespace Database\Seeders;

use App\Enums\PlacementTestStatus;
use App\Models\Language;
use App\Models\PlacementTest;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PlacementTestSeeder extends Seeder
{
    public function run(): void
    {
        // branch/level/course were hardcoded to 1. MySQL does not roll back
        // auto-increment, so on a second seed within the same connection those rows no
        // longer exist and every insert failed on a foreign key.
        $branchId = DB::table('branches')->value('id');
        $levelId = DB::table('levels')->value('id');

        if (! $branchId || ! $levelId) {
            $this->command->warn('No branches or levels found. Skipping Placement Test seeding.');

            return;
        }

        foreach (Language::all() as $language) {
            // Prefer a course that actually teaches this language.
            $courseId = DB::table('courses')
                ->where('branch_id', $branchId)
                ->where('language_id', $language->id)
                ->value('id')
                ?? DB::table('courses')->where('branch_id', $branchId)->value('id');

            if (! $courseId) {
                continue;
            }

            PlacementTest::withoutGlobalScopes()->create([
                'test_name' => "{$language->name} Placement Test",
                'language_id' => $language->id,
                'branch_id' => $branchId,
                'level_id' => $levelId,
                'course_id' => $courseId,
                'question_count' => 20,
                'duration_minutes' => 30,
                'status' => PlacementTestStatus::ACTIVE->value,
                'test_file' => url("/storage/placement-tests/{$language->name}-test.pdf"),
                'answer_file' => url("/storage/placement-tests/{$language->name}-answers.pdf"),
            ]);
        }
    }
}
