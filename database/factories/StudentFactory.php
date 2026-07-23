<?php

namespace Database\Factories;

use App\Models\Student;
use App\Models\User;
use App\Models\Branch;
use App\Models\Area;
use Illuminate\Database\Eloquent\Factories\Factory;

class StudentFactory extends Factory
{
    protected $model = Student::class;

    public function definition(): array
    {
        return [
            // Create a new User
            'user_id' => User::factory(),
            
            // Grab a random branch
            'governorate_id' => Branch::inRandomOrder()->first()->id ?? Branch::factory(),
            
            // Grab a random area for where they live
            'residence_area_id' => Area::inRandomOrder()->first()->id ?? Area::factory(),
            
            //'enrollment_date' => fake()->dateTimeBetween('-2 years', 'now'),
        ];
    }
}
