<?php

namespace Database\Seeders;

use App\Enums\AttendanceStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReservationFineSeeder extends Seeder
{
    public function run(): void
    {
        // A fine follows a missed session.
        $missed = DB::table('student_session_reservations as r')
            ->join('student_course as sc', 'sc.id', '=', 'r.student_course_id')
            // 'absent' now means a session that was actually missed: future bookings
            // are stored as 'scheduled', so this no longer fines students in advance.
            ->where('r.attended', AttendanceStatus::ABSENT->value)
            ->select('r.id as reservation_id', 'sc.id as student_course_id', 'sc.branch_id')
            ->limit(150)
            ->get();

        if ($missed->isEmpty()) {
            $this->command->warn('No missed sessions found. Skipping reservation fines.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($missed as $index => $row) {
            $rows[] = [
                'branch_id' => $row->branch_id,
                'reservation_id' => $row->reservation_id,
                'student_course_id' => $row->student_course_id,
                'fine_amount' => 10000,
                'paid' => $index % 2 === 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('reservation_fines')->insert($chunk);
        }
    }
}
