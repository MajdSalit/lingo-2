<?php

namespace Database\Factories;

use App\Models\Governorate;
use Illuminate\Database\Eloquent\Factories\Factory;

class GovernorateFactory extends Factory
{
    protected $model = Governorate::class;

    public function definition(): array
    {
        // Governorate.name is unique, so draw from the unique pool
        return [
            'name' => fake()->unique()->city(),
        ];
    }
}
