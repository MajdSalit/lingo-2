<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Accountant\SystemBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The dump itself (spec §2.6), on whichever driver the suite is running.
 *
 * That last clause is the point of the whole design: this file runs unchanged on MySQL
 * locally and on SQLite in CI, because the dump is written in PHP rather than shelled out
 * to a tool that only one of the two has. The two engines disagree about the backslash —
 * MySQL treats it as an escape character, SQLite has no escape character at all — so the
 * round-trip test below is not decoration either; it is the only thing standing between
 * this feature and a file that looks like a backup and cannot be restored.
 *
 * Storage::fake('local') everywhere, so a test run does not leave dumps of the testing
 * schema lying about in storage/app.
 */
class SystemBackupServiceTest extends TestCase
{
    use RefreshDatabase;

    private SystemBackupService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->service = new SystemBackupService;
    }

    private function dumpOf(DatabaseBackup $backup): string
    {
        $this->assertNotNull($backup->file_path, 'the backup recorded no file path');

        return (string) Storage::disk('local')->get($backup->file_path);
    }

    public function test_a_backup_writes_a_file_and_settles_the_row_as_completed(): void
    {
        $backup = $this->service->create(null);

        $this->assertSame(BackupStatus::COMPLETED, $backup->status);
        $this->assertNull($backup->error);
        $this->assertSame('backups/'.$backup->code.'.sql', $backup->file_path);
        $this->assertSame($backup->code.'.sql', $backup->file_name);
        $this->assertSame('local', $backup->disk);

        Storage::disk('local')->assertExists($backup->file_path);

        $this->assertGreaterThan(0, $backup->file_size_bytes);
        $this->assertSame(
            $backup->file_size_bytes,
            (int) Storage::disk('local')->size($backup->file_path),
            'the recorded size does not match the file on the disk'
        );

        // The whole schema, minus `migrations`. A single-digit count would mean the table
        // enumeration answered in a shape this driver does not use.
        $this->assertGreaterThan(50, $backup->table_count);
        $this->assertGreaterThan(0, $backup->row_count);

        // The row is settled in the database, not just on the object in hand.
        $this->assertDatabaseHas('database_backups', [
            'id' => $backup->id,
            'status' => BackupStatus::COMPLETED->value,
        ]);
    }

    /**
     * The header is the thing that keeps a data-only dump honest.
     *
     * `main_treasury_logs` carries the `prevent_treasury_logs_deletion` trigger, which is
     * created by a migration and is NOT in this file. Restoring these rows without
     * re-running the migrations would drop that protection silently, so the file says so
     * in the file.
     */
    public function test_the_header_states_what_the_dump_is_and_how_to_restore_it(): void
    {
        $sql = $this->dumpOf($this->service->create(null));

        $this->assertStringContainsString('DATA ONLY', $sql);
        $this->assertStringContainsString('no schema, no triggers, no views', $sql);
        $this->assertStringContainsString('migrate:fresh', $sql);
        $this->assertStringContainsString('prevent_treasury_logs_deletion', $sql);
        $this->assertStringContainsString('main_treasury_logs', $sql);

        // And it really is data-only: no DDL of any kind anywhere in the file.
        $this->assertStringNotContainsString('CREATE TABLE', $sql);
        $this->assertStringNotContainsString('CREATE TRIGGER', $sql);
        $this->assertStringNotContainsString('DROP TABLE', $sql);
    }

    public function test_the_dump_carries_the_rows_of_a_known_table(): void
    {
        $branch = Branch::factory()->create(['name' => 'Damascus Central']);

        $sql = $this->dumpOf($this->service->create(null));

        $this->assertStringContainsString('INSERT INTO `branches`', $sql);
        $this->assertStringContainsString('Damascus Central', $sql);
        $this->assertStringContainsString('(`id`, `name`,', $sql,
            'the column list is missing, so the INSERTs depend on column order');
        $this->assertMatchesRegularExpression('/VALUES \('.$branch->id.', /', $sql);
    }

    /**
     * **The restorability test**, and the only one that proves the file is worth taking.
     *
     * A row carrying Arabic (this schema holds it throughout), a single quote, a
     * backslash, a percent sign and a newline is dumped, deleted from the database, and
     * put back by executing the statement the dump wrote — then compared byte for byte.
     * Any escaping mistake shows up here as a changed value or a syntax error, on whatever
     * driver is running.
     *
     * DB::unprepared() rather than DB::statement(): a `?` inside a dumped string would be
     * read as a bind placeholder by a prepared statement and the execute would fail on the
     * parameter count.
     */
    public function test_the_emitted_sql_restores_a_row_carrying_arabic_a_quote_and_a_backslash(): void
    {
        $name = 'فرع دمشق المركزي';
        $description = 'O\'Brien\'s office \\ 100% "quoted" — سطر أول'."\n".'سطر ثانٍ';

        $branch = Branch::factory()->create(['name' => $name, 'description' => $description]);

        $sql = $this->dumpOf($this->service->create(null));

        // /s so a statement may span lines — SQLite has no escape sequence for a newline,
        // so a value containing one is written out with the newline in it. /m so `^` and
        // `$` anchor to line boundaries, which is what makes `;$` the statement end.
        preg_match_all('/^INSERT INTO `branches` .*?;$/ms', $sql, $matches);

        $statement = collect($matches[0])
            ->first(fn (string $s) => str_contains($s, 'VALUES ('.$branch->id.', '));

        $this->assertNotNull($statement, 'the dump has no INSERT for the branch that was just written');

        // Hard delete, not the model's soft delete: the row has to be genuinely gone or
        // the restore proves nothing.
        DB::table('branches')->where('id', $branch->id)->delete();
        $this->assertDatabaseMissing('branches', ['id' => $branch->id]);

        DB::unprepared($statement);

        $restored = DB::table('branches')->where('id', $branch->id)->first();

        $this->assertNotNull($restored, 'the dumped statement did not restore the row');
        $this->assertSame($name, $restored->name);
        $this->assertSame($description, $restored->description);
    }

    /**
     * Spec §2.6: a crash mid-dump must leave evidence.
     *
     * The listener fires from Connection::logQuery(), i.e. AFTER the statement has run, so
     * by the time it looks the pending row is really in the database and this is really
     * the state a killed process would leave behind.
     */
    public function test_the_attempt_is_recorded_as_pending_before_the_dump_starts(): void
    {
        Branch::factory()->create();

        $statusesWhenTheDumpStarted = null;

        DB::listen(function ($query) use (&$statusesWhenTheDumpStarted) {
            if ($statusesWhenTheDumpStarted !== null) {
                // Re-entrancy guard: the read below is itself a query and would land back
                // in here.
                return;
            }

            if (preg_match('/from [`"]branches[`"]/', $query->sql) !== 1) {
                return;
            }

            $statusesWhenTheDumpStarted = DB::table('database_backups')->pluck('status')->all();
        });

        $backup = $this->service->create(null);

        $this->assertSame([BackupStatus::PENDING->value], $statusesWhenTheDumpStarted,
            'the attempt was not on record as pending by the time the first table was read');
        $this->assertSame(BackupStatus::COMPLETED, $backup->status);
    }

    /**
     * Spec §6 case 9: a failed backup is still recorded, with its error.
     */
    public function test_a_failure_is_recorded_with_its_error_and_leaves_no_file(): void
    {
        Branch::factory()->create();

        $armed = true;

        DB::listen(function ($query) use (&$armed) {
            if ($armed && preg_match('/from [`"]branches[`"]/', $query->sql) === 1) {
                // One shot: the failure has to be recorded, and recording it is a query.
                $armed = false;

                throw new \RuntimeException('the disk went away mid-dump');
            }
        });

        $backup = $this->service->create(null);

        $this->assertSame(BackupStatus::FAILED, $backup->status);
        $this->assertStringContainsString('the disk went away mid-dump', (string) $backup->error);

        // A failed attempt has a row and no file — never a half-written one sitting next
        // to the real backups looking like one of them.
        $this->assertNull($backup->file_path);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->assertDatabaseHas('database_backups', [
            'id' => $backup->id,
            'status' => BackupStatus::FAILED->value,
            'file_path' => null,
        ]);
    }

    /**
     * The failure is recorded but NOT audited: `create_backup` names a backup that was
     * taken, and there is no file behind this one. The `database_backups` row is where a
     * failed attempt is accounted for.
     */
    public function test_a_completed_backup_is_audited_and_a_failed_one_is_not(): void
    {
        $backup = $this->service->create(null);

        $line = AuditLog::query()->where('action', AuditAction::CREATE_BACKUP->value)->sole();

        $this->assertSame('DatabaseBackups', $line->entity_name);
        $this->assertSame((string) $backup->id, $line->entity_id);
        // assertEquals, not assertSame: MySQL's JSON type normalises object key order on
        // the way back out.
        $this->assertEquals($backup->code, $line->metadata['code']);
        $this->assertEquals($backup->row_count, $line->metadata['row_count']);

        $armed = true;

        DB::listen(function ($query) use (&$armed) {
            if ($armed && preg_match('/from [`"]branches[`"]/', $query->sql) === 1) {
                $armed = false;

                throw new \RuntimeException('nope');
            }
        });

        $failed = $this->service->create(null);

        $this->assertSame(BackupStatus::FAILED, $failed->status);
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::CREATE_BACKUP->value)->count(),
            'a failed backup wrote an audit line claiming a backup was taken');
    }

    public function test_the_code_is_the_date_and_a_sequence_within_the_day(): void
    {
        $first = $this->service->create(null);
        $second = $this->service->create(null);

        $this->assertSame('BK-'.now()->format('Ymd').'-001', $first->code);
        $this->assertSame('BK-'.now()->format('Ymd').'-002', $second->code);
        $this->assertNotSame($first->file_path, $second->file_path);
    }

    /**
     * `migrations` is written by step 1 of the documented restore, and a second copy of
     * those rows breaks the next `migrate` and every `migrate:rollback`.
     */
    public function test_the_migrations_table_is_not_dumped(): void
    {
        User::factory()->create();

        $sql = $this->dumpOf($this->service->create(null));

        $this->assertStringNotContainsString('INSERT INTO `migrations`', $sql);
        // But the tables that carry real data are.
        $this->assertStringContainsString('INSERT INTO `users`', $sql);
    }

    /**
     * Tables come out alphabetically rather than in dependency order, so an import would
     * insert a child before its parent. The file turns the checks off around itself.
     */
    public function test_foreign_key_checks_are_disabled_around_the_import(): void
    {
        $sql = $this->dumpOf($this->service->create(null));

        $off = DB::connection()->getDriverName() === 'sqlite'
            ? 'PRAGMA foreign_keys=OFF;'
            : 'SET FOREIGN_KEY_CHECKS=0;';
        $on = DB::connection()->getDriverName() === 'sqlite'
            ? 'PRAGMA foreign_keys=ON;'
            : 'SET FOREIGN_KEY_CHECKS=1;';

        $this->assertStringContainsString($off, $sql);
        $this->assertStringContainsString($on, $sql);
        $this->assertLessThan(strpos($sql, $on), strpos($sql, $off));
    }

    public function test_the_recorded_row_count_matches_the_statements_in_the_file(): void
    {
        Branch::factory()->count(3)->create();

        $backup = $this->service->create(null);
        $sql = $this->dumpOf($backup);

        $this->assertSame(
            $backup->row_count,
            preg_match_all('/^INSERT INTO /m', $sql),
            'the row count on the record does not match the statements in the dump'
        );
    }

    /**
     * The list is institute-wide (spec §4.1), newest first, and keeps the failures — they
     * are half the value of it.
     */
    public function test_the_list_is_newest_first_and_includes_the_failures(): void
    {
        $old = DatabaseBackup::create([
            'code' => 'BK-20260101-001', 'file_name' => 'BK-20260101-001.sql',
            'file_path' => 'backups/BK-20260101-001.sql', 'disk' => 'local',
            'status' => BackupStatus::COMPLETED->value, 'table_count' => 70, 'row_count' => 900,
        ]);
        $broken = DatabaseBackup::create([
            'code' => 'BK-20260102-001', 'file_name' => 'BK-20260102-001.sql',
            'disk' => 'local', 'status' => BackupStatus::FAILED->value, 'error' => 'no space left on device',
        ]);

        $page = $this->service->index(15);

        $this->assertSame([$broken->id, $old->id], $page->pluck('id')->all());
        $this->assertSame(2, $page->total());
    }

    public function test_the_list_paginates(): void
    {
        foreach (range(1, 4) as $n) {
            DatabaseBackup::create([
                'code' => 'BK-20260101-00'.$n, 'file_name' => 'x.sql', 'disk' => 'local',
                'status' => BackupStatus::COMPLETED->value,
            ]);
        }

        $page = $this->service->index(2);

        $this->assertCount(2, $page->items());
        $this->assertSame(4, $page->total());
        $this->assertSame(2, $page->lastPage());
    }
}
