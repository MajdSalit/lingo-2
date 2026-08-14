<?php

namespace Database\Factories;

use App\Models\Area;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class StudentFactory extends Factory
{
    protected $model = Student::class;

    public function definition(): array
    {
        // `students` has no governorate_id column — the previous definition set one.
        return [
            'user_id' => User::factory(),
            'student_code' => 'ST-'.fake()->unique()->numerify('####-####'),
            'residence_area_id' => Area::inRandomOrder()->first()?->id ?? Area::factory(),
        ];
    }
}
