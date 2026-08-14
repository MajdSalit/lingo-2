<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HolidaySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $rows = [
            // branch_id null = institute-wide. instructor-schedule must still see these,
            // which is why it queries holidays withoutGlobalScopes().
            ['branch_id' => null, 'holiday_name' => 'Independence Day',
                'start_date' => $now->copy()->addDays(15)->toDateString(),
                'end_date' => $now->copy()->addDays(15)->toDateString(),
                'description' => 'National holiday', 'created_at' => $now, 'updated_at' => $now],
            ['branch_id' => null, 'holiday_name' => 'New Year',
                'start_date' => $now->copy()->addDays(20)->toDateString(),
                'end_date' => $now->copy()->addDays(21)->toDateString(),
                'description' => 'Institute closed', 'created_at' => $now, 'updated_at' => $now],
        ];

        foreach (DB::table('branches')->pluck('id') as $branchId) {
            $rows[] = ['branch_id' => $branchId, 'holiday_name' => 'Branch Maintenance',
                'start_date' => $now->copy()->addDays(25)->toDateString(),
                'end_date' => $now->copy()->addDays(25)->toDateString(),
                'description' => 'Branch closed for maintenance',
                'created_at' => $now, 'updated_at' => $now];
        }

        DB::table('holidays')->insert($rows);
    }
}
