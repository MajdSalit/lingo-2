<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SessionsSeeder extends Seeder
{
    public function run(): void
    {
        $lessonPlanIds = DB::table('lesson_plans')->pluck('id');
        $studentCourseIds = DB::table('student_course')->pluck('id');
        $sessionDate = now();

        foreach($lessonPlanIds as $lessonPlanId){
            
        }


    }
}
