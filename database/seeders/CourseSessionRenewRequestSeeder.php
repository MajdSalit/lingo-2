<?php

namespace Database\Seeders;

use App\Enums\SessionRenewRequestStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CourseSessionRenewRequestSeeder extends Seeder
{
    public function run(): void
    {
        $enrolments = DB::table('student_course')->where('ended', false)
            ->select('id', 'branch_id')->limit(150)->get();

        if ($enrolments->isEmpty()) {
            $this->command->warn('No active enrolments found. Skipping renew requests.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($enrolments as $enrolment) {
            // Half are still awaiting an admin: those carry no session count or price,
            // because the admin decides both per student.
            $pending = $enrolment->id % 2 === 0;

            $rows[] = [
                'student_course_id' => $enrolment->id,
                'branch_id' => $enrolment->branch_id,
                'renewal_sessions_count' => $pending ? null : 10,
                'price' => $pending ? null : 150000,
                'status' => $pending
                    ? SessionRenewRequestStatus::PENDING->value
                    : SessionRenewRequestStatus::ACCEPTED->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('course_session_renew_requests')->insert($chunk);
        }
    }
}
