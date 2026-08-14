<?php

namespace Database\Factories;

use App\Models\Level;
use Illuminate\Database\Eloquent\Factories\Factory;

class LevelFactory extends Factory
{
    protected $model = Level::class;

    public function definition(): array
    {
        // `levels.name` is unique()
        return ['name' => 'Level '.fake()->unique()->numberBetween(1, 100000)];
    }
}
