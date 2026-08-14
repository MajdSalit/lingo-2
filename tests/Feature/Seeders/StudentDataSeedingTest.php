<?php

namespace Tests\Feature\Seeders;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentDataSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_student_facing_table_is_populated(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach ([
            'student_session_reservations', 'teacher_courses', 'teacher_work_hour_schedules',
            'holidays', 'quiz_questions', 'quiz_question_answers', 'student_alerts',
            'student_session_summaries', 'student_certificate_requests',
            'course_session_renew_requests', 'student_international_exam_requests',
            'user_preferences', 'final_exam_appointments',
        ] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} was not seeded");
        }
    }

    public function test_enrolments_include_both_finished_and_active_courses(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, DB::table('student_course')->where('ended', true)->count(),
            'courses-completed would return an empty list');
        $this->assertGreaterThan(0, DB::table('student_course')->where('ended', false)->count(),
            'my-courses would return an empty list');
    }

    public function test_holidays_include_an_institute_wide_row(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, DB::table('holidays')->whereNull('branch_id')->count(),
            'the nullable branch_id path is never exercised without one');
    }
}
