<?php

namespace Database\Seeders;

use App\Enums\LibraryFileType;
use App\Models\Language;
use App\Models\LibraryFile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * library_files is seed-only for now: the Admin collection exposes a read endpoint
 * (getAllLanguagesFiles) but no upload endpoint — uploading language files is
 * Secretary FR 4.3-4.6, which is not part of this slice.
 */
class LibraryFileSeeder extends Seeder
{
    public function run(): void
    {
        $samples = [
            ['Grammar Handbook.pdf', LibraryFileType::PDF, 2621440],
            ['Pronunciation Practice Audio.mp3', LibraryFileType::AUDIO, 15938355],
            ['Lesson1.mp4', LibraryFileType::VIDEO, 20971520],
        ];

        // branch/level/course/directory were hardcoded to 1 and broke on a re-seed.
        $branchId = DB::table('branches')->value('id');
        $directoryId = DB::table('library_directories')->where('branch_id', $branchId)->value('id');

        if (! $branchId || ! $directoryId) {
            $this->command->warn('No branches or library directories found. Skipping Library File seeding.');

            return;
        }

        foreach (Language::all() as $language) {
            // Spread across real courses so my-course-details returns library content
            // for more than one course.
            $courses = DB::table('courses')
                ->where('branch_id', $branchId)
                ->where('language_id', $language->id)
                ->limit(3)
                ->get(['id', 'level_id']);

            foreach ($courses as $course) {
                foreach ($samples as [$name, $type, $size]) {
                    LibraryFile::withoutGlobalScopes()->create([
                        'file_name' => $name,
                        'file_type' => $type->value,
                        'size_bytes' => $size,
                        'language_id' => $language->id,
                        'branch_id' => $branchId,
                        'level_id' => $course->level_id,
                        'course_id' => $course->id,
                        'directory_id' => $directoryId,
                        'path' => url("/storage/library/{$course->id}-{$name}"),
                    ]);
                }
            }
        }
    }
}
