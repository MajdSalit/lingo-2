<?php

namespace Database\Seeders;

use App\Enums\ManagerAppointmentStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ManagerAppointmentSeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping manager appointments.');

            return;
        }

        $now = now();
        $statuses = ManagerAppointmentStatus::values();
        $rows = [];

        foreach ($branches as $branchId) {
            $secretaryId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            foreach ($statuses as $index => $status) {
                $rows[] = [
                    'secretary_id' => $secretaryId,
                    'branch_id' => $branchId,
                    'appointment_date' => $now->copy()->addDays($index + 1)->toDateString(),
                    'appointment_hour' => '11:00:00',
                    'appointer_name' => 'Walk-in visitor',
                    'description' => 'Enquiry about the intensive English programme.',
                    'status' => $status,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('manager_appointments')->insert($rows);
    }
}
