<?php

namespace Database\Seeders;

use App\Enums\CertificateRequestStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentCertificateRequestSeeder extends Seeder
{
    public function run(): void
    {
        // A certificate only makes sense for a finished course.
        $finished = DB::table('student_course')->where('ended', true)
            ->select('id', 'branch_id')->limit(200)->get();

        if ($finished->isEmpty()) {
            $this->command->warn('No completed enrolments found. Skipping certificate requests.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($finished as $enrolment) {
            $rows[] = [
                'student_course_id' => $enrolment->id,
                'branch_id' => $enrolment->branch_id,
                'price' => 25000,
                'status' => CertificateRequestStatus::RECEIVED->value,
                'paid_at' => $now->copy()->subDays(10),
                'delivered_at' => $now->copy()->subDays(5),
                'created_at' => $now->copy()->subDays(12),
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_certificate_requests')->insert($chunk);
        }
    }
}
