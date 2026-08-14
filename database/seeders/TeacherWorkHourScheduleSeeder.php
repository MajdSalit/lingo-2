<?php

namespace Database\Seeders;

use App\Enums\DayOfWeek;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherWorkHourScheduleSeeder extends Seeder
{
    public function run(): void
    {
        // teacher_courses carries branch_id; `teachers` itself has no branch column.
        $teacherBranches = DB::table('teacher_courses')
            ->select('teacher_id', 'branch_id')->distinct()->get();

        if ($teacherBranches->isEmpty()) {
            $this->command->warn('No teacher_courses found. Skipping work hour schedules.');

            return;
        }

        $now = now();
        $rows = [];

        $workingDays = [
            DayOfWeek::SUNDAY->value, DayOfWeek::MONDAY->value, DayOfWeek::TUESDAY->value,
            DayOfWeek::WEDNESDAY->value, DayOfWeek::THURSDAY->value,
        ];

        // A teacher may teach at more than one branch; one schedule per teacher is enough.
        foreach ($teacherBranches->unique('teacher_id') as $row) {
            foreach ($workingDays as $day) {
                $rows[] = [
                    'branch_id' => $row->branch_id,
                    'teacher_id' => $row->teacher_id,
                    'day' => $day,
                    'start_hour' => '08:00:00',
                    'end_hour' => '16:00:00',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('teacher_work_hour_schedules')->insert($chunk);
        }
    }
}
