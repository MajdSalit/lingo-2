<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentSessionSummarySeeder extends Seeder
{
    public function run(): void
    {
        // Only past sessions get a summary. The reservation carries student_course_id,
        // which carries branch_id — the summary table denormalises branch_id itself.
        $reservations = DB::table('student_session_reservations as r')
            ->join('student_course as sc', 'sc.id', '=', 'r.student_course_id')
            ->where('r.session_date', '<', now())
            ->select('r.id', 'sc.branch_id')
            ->limit(400)
            ->get();

        if ($reservations->isEmpty()) {
            $this->command->warn('No past sessions found. Skipping session summaries.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($reservations as $reservation) {
            $rows[] = [
                'student_session_reservation_id' => $reservation->id,
                'branch_id' => $reservation->branch_id,
                'summary' => 'In this session, we covered advanced terminology '
                    .'related to negotiations, project management, and client communication strategies.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_session_summaries')->insert($chunk);
        }
    }
}
