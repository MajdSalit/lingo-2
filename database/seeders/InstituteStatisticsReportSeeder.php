<?php

namespace Database\Seeders;

use App\Enums\ReportType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class InstituteStatisticsReportSeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping statistics reports.');

            return;
        }

        $now = now();
        $rows = [];

        foreach ($branches as $branchId) {
            $generatorId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            foreach (ReportType::values() as $type) {
                $rows[] = [
                    'branch_id' => $branchId,
                    'generator_id' => $generatorId,
                    'pdf' => null,
                    'type' => $type,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('institute_statistics_reports')->insert($rows);
    }
}
