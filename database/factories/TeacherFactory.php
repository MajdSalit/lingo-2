<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Factories\Factory;

class TeacherFactory extends Factory
{
    protected $model = Teacher::class;

    public function definition(): array
    {
        // `teachers` has no branch_id — the branch lives on the employee.
        return [
            'employee_id' => Employee::withoutGlobalScopes()->inRandomOrder()->first()?->id
                ?? Employee::factory(),
        ];
    }
}
