<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentCourseSeeder extends Seeder
{
    public function run(): void
    {
        $students = DB::table('students')->pluck('id');
        $studentCount = $students->count();

        // Fail-safe: Cannot enroll students if none exist
        if ($studentCount === 0) {
            $this->command->warn('No students found in the database. Skipping Course Enrollments.');

            return;
        }

        $courses = DB::table('courses')->pluck('branch_id', 'id');
        $student_courses = [];
        $now = now();

        foreach ($courses as $course => $branchId) {

            // Dynamic Cap: Request 10-20 students, OR the maximum available if less than 10 exist
            $randomNumberOfStudents = min(rand(10, 20), $studentCount);

            $enrolledStudents = $students->random($randomNumberOfStudents);

            foreach ($enrolledStudents as $enrolledStudent) {
                // Roughly a third are finished so courses-completed has rows to return.
                $ended = rand(1, 3) === 1;

                $student_courses[] = [
                    'student_id' => $enrolledStudent,
                    'course_id' => $course,
                    'branch_id' => $branchId,
                    'start_date' => $now->copy()->subMonths(rand(1, 8)),
                    'ended' => $ended,
                    'paid' => rand(100, 1000),
                    'total_price' => rand(1000, 10000),
                    'total_attended_sessions' => $ended ? 25 : rand(0, 20),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('student_course')->insert($student_courses);
    }
}
