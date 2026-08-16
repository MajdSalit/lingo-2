<?php

namespace Tests\Feature\Seeders;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContentDataSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_content_and_admin_table_is_populated(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach ([
            'announcements', 'announcments_multimedia', 'about_us_sections',
            'about_us_section_multimedia', 'admin_student_notes',
            'student_blacklists', 'manager_appointments',
        ] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} was not seeded");
        }
    }

    public function test_announcements_include_an_institute_wide_row(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, DB::table('announcements')->whereNull('branch_id')->count());
    }

    /**
     * No table in the schema is left without rows after a full seed. The table list is
     * read from the migrations rather than from the connection, because the driver-
     * specific listing calls differ between MySQL (local) and SQLite (CI).
     */
    public function test_no_table_in_the_schema_is_left_empty(): void
    {
        $this->seed(DatabaseSeeder::class);

        $skip = [
            'migrations', 'password_reset_tokens', 'failed_jobs', 'personal_access_tokens',
            'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches',
            // The inventory workflow tables are deliberately left unseeded (Phase 2 spec
            // §6): they are the write paths under test, and seeding them would let a
            // broken one hide behind plausible read output. The catalogue and the stock
            // levels those paths act on *are* seeded, and are checked above.
            'inventory_supply_requests', 'shipments', 'shipment_items',
            'inventory_adjustments', 'inventory_physical_counts', 'student_deliverables',
            // Same reasoning for Phase 3 (spec §2.3, §2.4, §2.6): audit lines, staff
            // notifications and backup records are produced by the write paths under
            // test. staff_tasks IS seeded, because no endpoint in this API creates one.
            'audit_logs', 'staff_notifications', 'database_backups',
            // Phase 4 (spec §3.2, §3.5, §3.6), same reasoning again: a dispense, a
            // dashboard dismissal and a shipment receipt confirmation are all write
            // paths under test, and seeding them would let a broken one hide behind
            // plausible read output. registration_receipts and payroll_periods ARE
            // seeded — their endpoints have a read side that needs rows.
            'inventory_operations', 'dashboard_activity_dismissals',
            'shipment_receipt_confirmations',
        ];

        $empty = [];
        foreach ($this->tablesDeclaredInMigrations() as $table) {
            if (in_array($table, $skip, true)) {
                continue;
            }
            if (DB::table($table)->count() === 0) {
                $empty[] = $table;
            }
        }

        $this->assertSame([], $empty, 'These tables have no rows after a full seed: '.implode(', ', $empty));
    }

    /** @return list<string> */
    private function tablesDeclaredInMigrations(): array
    {
        $tables = [];

        foreach (glob(database_path('migrations/*.php')) as $file) {
            preg_match_all("/Schema::create\('([a-z_]+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $table) {
                $tables[$table] = true;
            }
        }

        return array_keys($tables);
    }
}
