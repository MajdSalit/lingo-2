<?php

namespace Database\Factories;

use App\Models\LessonPlan;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Factories\Factory;

class LessonPlanFactory extends Factory
{
    protected $model = LessonPlan::class;

    public function definition(): array
    {
        return [
            'teacher_id' => Teacher::inRandomOrder()->first()?->id ?? Teacher::factory(),
            'plan_date' => now()->toDateString(),
        ];
    }
}
