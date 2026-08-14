<?php

namespace Database\Factories;

use App\Enums\LibraryFileType;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\libraryDirectory;
use App\Models\LibraryFile;
use Illuminate\Database\Eloquent\Factories\Factory;

class LibraryFileFactory extends Factory
{
    protected $model = LibraryFile::class;

    public function definition(): array
    {
        $name = fake()->word().'.pdf';

        // branch_id, level_id, course_id and directory_id are all NOT NULL foreign keys.
        // They were absent here, so every LibraryFile::factory() call failed on insert.
        $course = Course::withoutGlobalScopes()->inRandomOrder()->first() ?? Course::factory()->create();

        return [
            'file_name' => $name,
            'file_type' => fake()->randomElement(LibraryFileType::values()),
            'size_bytes' => fake()->numberBetween(1024, 20971520),
            'branch_id' => $course->branch_id,
            'language_id' => $course->language_id ?? Language::factory(),
            'level_id' => $course->level_id ?? Level::factory(),
            'course_id' => $course->id,
            'directory_id' => libraryDirectory::withoutGlobalScopes()
                ->where('branch_id', $course->branch_id)->value('id')
                ?? libraryDirectory::withoutGlobalScopes()->create([
                    'branch_id' => $course->branch_id,
                    'name' => 'Seeded Directory',
                ])->id,
            'path' => url("/storage/library/{$name}"),
        ];
    }
}
