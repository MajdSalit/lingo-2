<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FinalExamAppointmentSeeder extends Seeder
{
    public function run(): void
    {
        $enrolments = DB::table('student_course')->where('ended', false)
            ->select('id', 'branch_id')->limit(100)->get();
        $secretaries = DB::table('employees')->pluck('id');

        if ($enrolments->isEmpty()) {
            $this->command->warn('No active enrolments found. Skipping final exam appointments.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($enrolments as $enrolment) {
            $rows[] = [
                'student_course_id' => $enrolment->id,
                'branch_id' => $enrolment->branch_id,
                'secretary_id' => $secretaries->isEmpty() ? null : $secretaries->random(),
                'scheduled_at' => $now->copy()->addDays(rand(5, 30)),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('final_exam_appointments')->insert($chunk);
        }
    }
}
