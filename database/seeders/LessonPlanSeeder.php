<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LessonPlanSeeder extends Seeder
{
    public function run(): void
    {

        $teachers = DB::table('teachers')->pluck('id');

        $lessonPlans = [];

        foreach ($teachers as $teacher) {
            $lessonPlans[] = [
                'teacher_id' => $teacher,
                'plan_date' => now()->toDateTime(),
                'created_at' => now(),
                'updated_at' => now()
            ];
        }

        DB::table('lesson_plans')->insert($lessonPlans);
    }
}
