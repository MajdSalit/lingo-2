<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use Illuminate\Database\Eloquent\Factories\Factory;

class CourseFactory extends Factory
{
    protected $model = Course::class;

    public function definition(): array
    {
        return [
            'course_name' => 'level 1',
            // Grab a random branch that we already created in our BranchSeeder
            'branch_id' => Branch::inRandomOrder()->first()?->id ?? Branch::factory(),
            // Null-safe: on an empty database these fell over with "property id on null"
            'language_id' => Language::inRandomOrder()->first()?->id ?? Language::factory(),
            'level_id' => Level::inRandomOrder()->first()?->id ?? Level::factory(),
            // Faker generates a fake catchphrase (e.g., "Advanced English Grammar")
            'description' => fake()->paragraph(),
            'price_in_dollar' => fake()->randomElement([50000, 75000, 100000, 150000]),
            'price_in_new_syp' => fake()->randomElement([50000, 75000, 100000, 150000]),
            'session_count' => 28,
            'duration' => 120,
        ];
    }
}
