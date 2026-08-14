<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherCourseSeeder extends Seeder
{
    public function run(): void
    {
        $teachers = DB::table('teachers')->pluck('id');
        $courses = DB::table('courses')->pluck('branch_id', 'id');

        if ($teachers->isEmpty() || $courses->isEmpty()) {
            $this->command->warn('No teachers or courses found. Skipping TeacherCourse seeding.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($courses as $courseId => $branchId) {
            // Two instructors per course, matching the CDC's Featured Courses example.
            foreach ($teachers->random(min(2, $teachers->count()))->all() as $teacherId) {
                $rows[] = [
                    'teacher_id' => $teacherId,
                    'course_id' => $courseId,
                    'branch_id' => $branchId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('teacher_courses')->insert($chunk);
        }
    }
}
