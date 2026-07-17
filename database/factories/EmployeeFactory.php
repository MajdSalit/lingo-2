<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\User;
use App\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;

class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return [
            // Create a brand new User automatically and grab its ID
            'user_id' => User::factory(),
            
            // Grab a random existing branch
            'branch_id' => Branch::inRandomOrder()->first()->id ?? Branch::factory(),
            
            //'salary' => fake()->numberBetween(200000, 800000),
            //'hire_date' => fake()->dateTimeBetween('-5 years', 'now'),
        ];
    }
}
