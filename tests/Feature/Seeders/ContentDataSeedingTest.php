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
