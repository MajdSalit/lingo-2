<?php

namespace Tests\Feature\Seeders;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationalDataSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_finance_and_operations_table_is_populated(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach ([
            'commission_rules', 'employee_commission_rule', 'employee_ledgers',
            'main_treasuries', 'main_treasury_logs', 'employee_payrolls', 'teacher_payrolls',
            'reservation_fines', 'monthly_teacher_quotas', 'teacher_session_prices',
            'complaints', 'institute_statistics_reports',
        ] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} was not seeded");
        }
    }

    public function test_payroll_rows_respect_the_unique_period_lock(): void
    {
        $this->seed(DatabaseSeeder::class);

        // The migration has unique(['employee_id','month','year']); a duplicate would
        // have thrown during seeding, so reaching here with rows present is the assertion.
        $this->assertGreaterThan(0, DB::table('employee_payrolls')->count());
        $this->assertGreaterThan(0, DB::table('teacher_payrolls')->count());
    }
}
