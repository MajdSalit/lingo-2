<?php

namespace Database\Seeders;

use App\Enums\InternationalExamRequestStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentInternationalExamRequestSeeder extends Seeder
{
    public function run(): void
    {
        // This table keeps student_id AND course_id: course_id is the course itself,
        // not an enrolment, so the student is not derivable from it.
        $enrolments = DB::table('student_course')
            ->select('student_id', 'course_id', 'branch_id')->limit(120)->get();

        if ($enrolments->isEmpty()) {
            $this->command->warn('No enrolments found. Skipping international exam requests.');

            return;
        }

        $now = now();
        $statuses = InternationalExamRequestStatus::values();
        $rows = [];

        foreach ($enrolments as $index => $enrolment) {
            $rows[] = [
                'student_id' => $enrolment->student_id,
                'course_id' => $enrolment->course_id,
                'branch_id' => $enrolment->branch_id,
                'price' => 500000,
                'status' => $statuses[$index % count($statuses)],
                'notes' => 'Requested through the student application.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_international_exam_requests')->insert($chunk);
        }
    }
}
