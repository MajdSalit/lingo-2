<?php

namespace Database\Seeders;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SessionsSeeder extends Seeder
{
    public function run(): void
    {
        $lessonPlanIds = DB::table('lesson_plans')->pluck('id');
        $studentCourseIds = DB::table('student_course')->pluck('id');

        if ($lessonPlanIds->isEmpty() || $studentCourseIds->isEmpty()) {
            $this->command->warn('No lesson plans or enrolments found. Skipping Sessions seeding.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($studentCourseIds as $studentCourseId) {
            // 6 past sessions with a real attendance record, 2 upcoming ones.
            for ($i = 6; $i >= 1; $i--) {
                $rows[] = [
                    'lesson_plan_id' => $lessonPlanIds->random(),
                    'student_course_id' => $studentCourseId,
                    'session_date' => $now->copy()->subDays($i * 3),
                    'dual_session' => 0,
                    'is_fixed' => 1,
                    'session_type' => $i % 2 === 0 ? SessionType::VIRTUAL->value : SessionType::ON_SITE->value,
                    'attended' => $i === 3 ? AttendanceStatus::ABSENT->value : AttendanceStatus::ATTENDED->value,
                    'session_content' => 'Session content placeholder',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ([2, 5] as $daysAhead) {
                $rows[] = [
                    'lesson_plan_id' => $lessonPlanIds->random(),
                    'student_course_id' => $studentCourseId,
                    'session_date' => $now->copy()->addDays($daysAhead),
                    'dual_session' => 0,
                    'is_fixed' => 0,
                    'session_type' => SessionType::VIRTUAL->value,
                    // Not yet held — no longer misfiled as an absence.
                    'attended' => AttendanceStatus::SCHEDULED->value,
                    'session_content' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        // Chunked: ~8 rows per enrolment in one insert exceeds SQLite's variable limit.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_session_reservations')->insert($chunk);
        }
    }
}
