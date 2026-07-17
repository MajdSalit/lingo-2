<?php
namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Student;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Run the System Data First (So branches and areas exist)
        $this->call([
            RoleSeeder::class,
            LocationSeeder::class,
            BranchSeeder::class,
        ]);
        
        // Inside DatabaseSeeder.php run() method, before Course::factory()
        $languages = ['English', 'French', 'German', 'Spanish'];
        foreach ($languages as $lang) {
            \App\Models\Language::firstOrCreate(['name' => $lang]);
        }

        $levels = ['1', '2', '3', '4', 'ENT', 'ADV', 'IELTS', 'CONV'];
        foreach ($levels as $lvl) {
            \App\Models\Level::firstOrCreate(['name' => $lvl]);
        }

        // 2. Unleash the Factories to generate Volume Data
        // Let's create 20 Courses, 10 Employees, and 100 Students
        Course::factory(20)->create();
        Employee::factory(10)->create();
        Student::factory(100)->create();

    }
}