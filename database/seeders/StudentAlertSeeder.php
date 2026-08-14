<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentAlertSeeder extends Seeder
{
    private const ALERTS = [
        'Your Advanced French Phonetics class starts in 5 minutes. Join the virtual classroom now.',
        'The laboratory session originally scheduled for Tuesday has been moved to Thursday at 3:00 PM.',
        'Professor Arnold left a comment on your "Written Expression" assignment.',
        'Your certificate of completion is now available for collection.',
    ];

    public function run(): void
    {
        // student_course is the only place a student's branch is recorded.
        $enrolments = DB::table('student_course')
            ->select('student_id', 'branch_id')->distinct()->get();

        if ($enrolments->isEmpty()) {
            $this->command->warn('No enrolments found. Skipping StudentAlert seeding.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($enrolments->unique('student_id') as $enrolment) {
            foreach (self::ALERTS as $offset => $alert) {
                $rows[] = [
                    'student_id' => $enrolment->student_id,
                    'branch_id' => $enrolment->branch_id,
                    'alert' => $alert,
                    // Half read, half unread, so the read_at index gets exercised.
                    'read_at' => $offset % 2 === 0 ? null : $now->copy()->subHours($offset),
                    'created_at' => $now->copy()->subHours($offset + 1),
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_alerts')->insert($chunk);
        }
    }
}
