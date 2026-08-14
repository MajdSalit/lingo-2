<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ComplaintSeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');
        $userIds = DB::table('users')->whereNull('deleted_at')->pluck('id');

        if ($branches->isEmpty() || $userIds->count() < 2) {
            $this->command->warn('Not enough users or branches. Skipping complaints.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($branches as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            foreach ([['low', 'pending'], ['high', 'investigating'], ['medium', 'resolved']] as $i => [$priority, $status]) {
                $parties = $userIds->random(2)->values();

                $rows[] = [
                    'branch_id' => $branchId,
                    'complainant_id' => $parties[0],
                    'accused_id' => $parties[1],
                    'title' => 'Scheduling conflict report',
                    'description' => 'A session was double-booked for the same room.',
                    'attachment_file' => null,
                    'priority' => $priority,
                    'status' => $status,
                    'resolution_notes' => $status === 'resolved' ? 'Room reassigned.' : null,
                    'resolved_by' => $status === 'resolved' ? $employeeId : null,
                    'resolved_at' => $status === 'resolved' ? $now : null,
                    'created_at' => $now->copy()->subDays($i + 1),
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('complaints')->insert($rows);
    }
}
