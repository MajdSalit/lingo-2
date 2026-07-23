<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CourseSeeder extends Seeder
{
    public function run(): void
    {


        $languages = DB::table('languages')->pluck('id');
        $levels = DB::table('levels')->pluck('id');
        $branches = DB::table('branches')->pluck('id');
        $courses = [];

        foreach ($branches as $branch) {
            foreach ($languages as $language) {
                foreach ($levels as $level) {
                    // price, duration, session count, contract-url

                    $courses[] = [
                        'course_name' => $language,
                        'branch_id' => $branch,
                        'level_id' => $level,
                        'language_id' => $language,
                        'price_in_dollar' => 300,
                        'price_in_new_syp' => 500,
                        'duration' => 30,
                        'session_count' => 25,
                        'contract' => 'http://dummyURL.com',
                        'created_at' => now(),
                        'updated_at' => now()
                    ];
                }
            }
        }


        DB::table('courses')->insert($courses);
    }
}
