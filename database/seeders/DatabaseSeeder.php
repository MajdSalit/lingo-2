<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;



class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Run the System Data First (So branches and areas exist)
        $this->call([
            // UserSeeder::class,
            // GovernoratesSeeder::class,
            // AreasSeeder::class,
            // BranchSeeder::class,
            // EmployeeSeeder::class,
            // AuthorizationSeeder::class,
            // TeacherSeeder::class,
            // StudentSeeder::class,
            // LanguageSeeder::class,
            // LevelSeeder::class,
            // CourseSeeder::class,
            // StudentCourseSeeder::class,
            LessonPlanSeeder::class,
        ]);
    }
}
