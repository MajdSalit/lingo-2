<?php

namespace Database\Factories;

use App\Enums\PlacementTestStatus;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\PlacementTest;
use Illuminate\Database\Eloquent\Factories\Factory;

class PlacementTestFactory extends Factory
{
    protected $model = PlacementTest::class;

    public function definition(): array
    {
        // branch_id, level_id and course_id are all NOT NULL foreign keys. They were
        // absent here, so every PlacementTest::factory() call failed on insert.
        $course = Course::withoutGlobalScopes()->inRandomOrder()->first() ?? Course::factory()->create();

        return [
            'test_name' => fake()->words(3, true).' Placement Test',
            'branch_id' => $course->branch_id,
            'language_id' => $course->language_id ?? Language::factory(),
            'level_id' => $course->level_id ?? Level::factory(),
            'course_id' => $course->id,
            'question_count' => fake()->numberBetween(10, 60),
            'duration_minutes' => fake()->numberBetween(15, 90),
            'status' => PlacementTestStatus::ACTIVE->value,
            'test_file' => url('/storage/placement-tests/'.fake()->uuid().'.pdf'),
        ];
    }
}
