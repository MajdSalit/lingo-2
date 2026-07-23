<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentCourseSeeder extends Seeder
{
    public function run(): void
    {

        $students = DB::table('students')->pluck('id');
        $courses = DB::table('courses')->pluck('id');

        $student_courses = [];

        foreach ($courses as $course) {

            $randomNumberOfStudents = rand(10, 20);

            $enrolledStudents = $students->random($randomNumberOfStudents);

            foreach ($enrolledStudents as $enrolledStudent) {
                $student_courses[] = [
                    'student_id' => $enrolledStudent,
                    'course_id' => $course,
                    'start-date' => now(),
                    'paid' => rand(100.0, 1000.0),
                    'total_price' => rand(1000.0, 10000.0),
                    'created_at' => now(),
                    'updated_at' => now()
                ];
            }
        }

        DB::table('student_course')->insert($student_courses);
    }
}
