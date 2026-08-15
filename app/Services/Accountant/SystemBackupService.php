<?php

namespace App\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Models\DatabaseBackup;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The database dump, written in PHP because the technique has to work on two engines.
 *
 * Spec §2.6: a **logical, data-only** dump — every table enumerated from the schema, its
 * rows read in chunks and emitted as INSERT statements onto the `local` disk. Nothing is
 * shelled out. Even where `mysqldump` happens to be installed it is useless to CI, which
 * runs SQLite; one implementation that runs identically on both is worth more than two
 * that each cover half the deployments.
 *
 * Undecorated and without an interface, the same treatment AuditLogger and StaffNotifier
 * get — spec §5 keeps backups out of the cache on purpose (a stale backup list is a safety
 * problem, not a performance one), and an interface here would invite a Cached() layer
 * around the one read that must never be stale. Laravel resolves the concrete class on its
 * own, so it needs no binding in AppServiceProvider either.
 *
 * Two properties this class is built around:
 *
 * 1. **THE ATTEMPT IS RECORDED BEFORE THE WORK STARTS.** The row is inserted `pending`
 *    and settled afterwards, so a process killed mid-dump leaves a pending row rather than
 *    no trace at all. Nothing here opens a transaction: a pending row that is not
 *    committed until the dump finishes is not evidence of anything.
 * 2. **A FAILURE IS RECORDED, NOT SWALLOWED AND NOT THROWN AWAY.** create() answers with
 *    the row either way, carrying `status = failed` and the error; a backup log that only
 *    records its successes cannot tell you it stopped working.
 */
class SystemBackupService
{
    /** Where dumps land on the disk below. Relative — Storage works in relative paths. */
    public const DIRECTORY = 'backups';

    /**
     * `local` (storage/app), never `public`: storage/app/public is web-reachable through
     * the storage symlink, and a full data dump of the institute is the last file that
     * should be fetchable by URL. The column defaults to the same value.
     */
    public const DISK = 'local';

    /**
     * Rows read per query. Small enough that no table is ever held in memory, large enough
     * that a 50,000-row table is 100 round trips rather than 50,000.
     */
    private const CHUNK = 500;

    /**
     * `migrations` is deliberately not dumped.
     *
     * The documented restore is `migrate:fresh` **then** import, and step one writes this
     * table itself. Importing a second copy of those rows would leave every migration
     * listed twice, which breaks the batch arithmetic the next `migrate` and every
     * `migrate:rollback` depend on. The header says so in the file.
     */
    private const EXCLUDED_TABLES = ['migrations'];

    /**
     * Defaulted, like the logger parameter on every other audited service (Task 3): the
     * container still injects its own instance for a class-typed parameter, and hand-built
     * `new SystemBackupService` in a test keeps working.
     */
    public function __construct(
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    /**
     * Take one backup.
     *
     * @param  int|null  $employeeId  null = the scheduler, which does not exist yet
     * @return DatabaseBackup always saved: `completed` with a file, or `failed` with the
     *                        error that stopped it. Only a failure to record the attempt
     *                        AT ALL propagates — at that point there is nothing to answer
     *                        with and nothing would be written down.
     */
    public function create(?int $employeeId = null): DatabaseBackup
    {
        $backup = $this->openAttempt($employeeId);

        try {
            // The dump is built whole before a single byte reaches the disk (see
            // writeDump), so a failure anywhere in here leaves NO file — a half-written
            // dump sitting next to a completed one, both looking like backups, is the
            // failure mode this ordering removes.
            [$path, $tables, $rows, $bytes] = $this->writeDump($backup->code);

            $backup->forceFill([
                'status' => BackupStatus::COMPLETED->value,
                'file_path' => $path,
                'file_size_bytes' => $bytes,
                'table_count' => $tables,
                'row_count' => $rows,
                'error' => null,
            ])->save();
        } catch (\Throwable $e) {
            return $this->recordFailure($backup, $e);
        }

        // After the row is settled, not before: an audit line claiming a backup was taken
        // must not outlive a dump that failed. There is no transaction to sit inside here
        // — the file is written outside the database and the two saves are independent —
        // so "last inside the transaction" (Task 3) becomes "last, after the row is true".
        //
        // Scalars and already-loaded attributes only: these arguments are evaluated BEFORE
        // record() is entered, so its catch(\Throwable) does not cover them.
        $this->audit->record(
            AuditAction::CREATE_BACKUP->value,
            'DatabaseBackups',
            (string) $backup->id,
            [
                'code' => $backup->code,
                'disk' => $backup->disk,
                'table_count' => $tables,
                'row_count' => $rows,
                'file_size_bytes' => $bytes,
            ],
        );

        return $backup;
    }

    /**
     * Every attempt ever made, newest first.
     *
     * Institute-wide (spec §4.1): a database dump is not per-branch, so there is no branch
     * predicate here and no branch in any key. The failures are half the value of the
     * list, so nothing is filtered out of it.
     */
    public function index(int $perPage = 15): LengthAwarePaginator
    {
        return DatabaseBackup::query()
            // withoutGlobalScope('branch') because Employee carries BelongsToBranch and
            // this list is institute-wide: a backup taken by another branch's accountant
            // would otherwise report no author at all. withTrashed() on both because
            // Employee and User soft-delete and the record outlives the person.
            ->with(['createdBy' => fn ($q) => $q
                ->withoutGlobalScope('branch')
                ->withTrashed()
                ->with(['user' => fn ($user) => $user->withTrashed()]),
            ])
            // By id, not created_at: two backups taken in the same second cannot swap
            // places between page 1 and page 2 under a total ordering.
            ->latest('id')
            ->paginate($perPage);
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * Write the row that says an attempt is under way, before anything can go wrong.
     *
     * `file_path` stays null here, per the migration's own note: a pending attempt has no
     * file yet and a failed one never will, so a non-null path means a dump that exists.
     */
    private function openAttempt(?int $employeeId): DatabaseBackup
    {
        $prefix = 'BK-'.now()->format('Ymd').'-';

        // `code` is unique, and the sequence is derived from a read — two accountants
        // pressing the button together would compute the same number and one insert would
        // be refused. Retrying re-reads the sequence rather than handing that caller a
        // 500, and three attempts is past any realistic contention on an endpoint one
        // person uses a few times a day.
        for ($attempt = 1; ; $attempt++) {
            $code = $prefix.str_pad((string) $this->nextSequence($prefix), 3, '0', STR_PAD_LEFT);

            try {
                return DatabaseBackup::create([
                    'code' => $code,
                    'file_name' => $code.'.sql',
                    'disk' => self::DISK,
                    'status' => BackupStatus::PENDING->value,
                    'created_by' => $employeeId,
                ]);
            } catch (QueryException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    private function nextSequence(string $prefix): int
    {
        // Ordered by code rather than id so a row inserted out of order cannot hand back a
        // sequence that is already taken. The prefix is fixed text — no `%` or `_` in it —
        // so the LIKE needs no escaping, on either driver.
        $last = DatabaseBackup::query()
            ->where('code', 'like', $prefix.'%')
            ->orderByDesc('code')
            ->value('code');

        return $last === null ? 1 : ((int) substr($last, strlen($prefix))) + 1;
    }

    /**
     * Settle a failed attempt: the row keeps the error, and there is no file to point at.
     *
     * @return DatabaseBackup the same row, so the caller can answer with the failure
     */
    private function recordFailure(DatabaseBackup $backup, \Throwable $e): DatabaseBackup
    {
        $message = $e->getMessage() === '' ? $e::class : $e->getMessage();

        Log::error('[SystemBackupService] backup '.$backup->code.' failed: '.$message);

        try {
            $backup->forceFill([
                'status' => BackupStatus::FAILED->value,
                'file_path' => null,
                // `error` is TEXT, and a driver exception can carry the whole failing
                // statement. Truncated so a monstrous message cannot be the reason the
                // record of the failure also fails to save.
                'error' => Str::limit($message, 2000),
            ])->save();
        } catch (\Throwable $inner) {
            // The evidence could not be written either. The file channel is the last place
            // left to put it; the caller still gets the row, in memory, saying `failed`.
            $backup->status = BackupStatus::FAILED;
            $backup->error = $message;

            Log::error('[SystemBackupService] backup '.$backup->code.' could not even record its own '
                .'failure. Save error: '.$inner->getMessage());
        }

        return $backup;
    }

    /**
     * Build the dump and put it on the disk.
     *
     * The statements are assembled into a `php://temp` stream, which keeps the first 8 MB
     * in memory and spills to a temporary file after that, then handed to the disk as a
     * stream. Storage has no incremental append that is not a read-modify-write of the
     * whole file, so this is what keeps memory bounded on the way OUT while the chunked
     * reads keep it bounded on the way IN. It also means the file appears only once it is
     * complete.
     *
     * @return array{0: string, 1: int, 2: int, 3: int} path, tables, rows, bytes
     */
    private function writeDump(string $code): array
    {
        $path = self::DIRECTORY.'/'.$code.'.sql';
        $tables = $this->tables();
        $rows = 0;

        $stream = fopen('php://temp/maxmemory:'.(8 * 1024 * 1024), 'w+b');

        if ($stream === false) {
            throw new \RuntimeException('could not open a temporary stream for the dump');
        }

        try {
            fwrite($stream, $this->header($code, $tables));

            foreach ($tables as $table) {
                $rows += $this->dumpTable($stream, $table);
            }

            fwrite($stream, $this->footer(count($tables), $rows));

            rewind($stream);

            // put() would read the stream into a string; writeStream() copies it through.
            Storage::disk(self::DISK)->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }

        if (! Storage::disk(self::DISK)->exists($path)) {
            // The `local` disk is configured with 'throw' => false, so a failed write is a
            // false return rather than an exception. Unchecked, that would settle the row
            // as `completed` with no file behind it — the one outcome worse than a failure.
            throw new \RuntimeException('the dump could not be written to the '.self::DISK.' disk at '.$path);
        }

        return [$path, count($tables), $rows, (int) Storage::disk(self::DISK)->size($path)];
    }

    /**
     * The tables to dump, alphabetically, base tables only.
     *
     * Both drivers answer `getAllTables()` in their own shape: MySQL gives
     * `['Tables_in_lingo' => 'students', 'Table_type' => 'BASE TABLE']` and SQLite gives
     * `['type' => 'table', 'name' => 'students']`, which is why the name is read by key
     * first and by position second rather than one way or the other.
     *
     * @return array<int, string>
     */
    private function tables(): array
    {
        $names = [];

        foreach (Schema::getAllTables() as $row) {
            $values = (array) $row;

            // A view carries no rows of its own and the header promises none; MySQL is the
            // only one of the two that reports them here.
            if (($values['Table_type'] ?? 'BASE TABLE') !== 'BASE TABLE') {
                continue;
            }

            $name = $values['name'] ?? (array_values($values)[0] ?? null);

            if (! is_string($name) || $name === '' || str_starts_with($name, 'sqlite_')) {
                continue;
            }

            if (in_array($name, self::EXCLUDED_TABLES, true)) {
                continue;
            }

            $names[] = $name;
        }

        // Alphabetical, not dependency order — which is exactly why the header disables
        // foreign key checks around the import.
        sort($names);

        return $names;
    }

    /**
     * One table, read in chunks, written as one INSERT per row.
     *
     * Keyset pagination on `id` where there is one: OFFSET makes the database walk and
     * discard everything it has already handed over, so a large table degrades into a
     * quadratic scan. Tables without an `id` fall back to an offset walk ordered by every
     * column — a total order in everything except fully identical rows, and two rows that
     * are identical produce identical output whichever way round they come out.
     *
     * One statement per row rather than a batched multi-row INSERT: an import that trips
     * over one bad row then loses that row alone, and the file stays greppable.
     *
     * @param  resource  $stream
     * @return int rows written
     */
    private function dumpTable($stream, string $table): int
    {
        $columns = Schema::getColumnListing($table);

        if ($columns === []) {
            return 0;
        }

        $prefix = 'INSERT INTO '.$this->identifier($table).' ('
            .implode(', ', array_map(fn ($c) => $this->identifier($c), $columns)).') VALUES ';

        $keyed = in_array('id', $columns, true);
        $written = 0;
        $cursor = null;
        $offset = 0;

        fwrite($stream, PHP_EOL.'-- '.$table.PHP_EOL);

        while (true) {
            $query = DB::table($table)->limit(self::CHUNK);

            if ($keyed) {
                $query->orderBy('id');

                if ($cursor !== null) {
                    $query->where('id', '>', $cursor);
                }
            } else {
                foreach ($columns as $column) {
                    $query->orderBy($column);
                }

                $query->offset($offset);
            }

            $chunk = $query->get();

            if ($chunk->isEmpty()) {
                return $written;
            }

            foreach ($chunk as $row) {
                $values = (array) $row;

                // Read BY COLUMN NAME rather than in the order the driver returned them,
                // so the values cannot drift out of step with the column list above.
                $literals = array_map(fn ($c) => $this->literal($values[$c] ?? null), $columns);

                fwrite($stream, $prefix.'('.implode(', ', $literals).');'.PHP_EOL);

                $written++;
                $cursor = $keyed ? $values['id'] : null;
            }

            $offset += $chunk->count();

            if ($chunk->count() < self::CHUNK) {
                return $written;
            }
        }
    }

    /**
     * Backticks on both engines. MySQL requires them for a reserved word used as a column
     * name, and SQLite accepts them for exactly that compatibility. A backtick inside an
     * identifier is doubled — impossible in a Laravel migration, but a dump that can be
     * broken by a table name is not a dump.
     */
    private function identifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * One value as a SQL literal, correct for the engine it came out of.
     */
    private function literal(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            // var_export, not a cast: (string) 1.0E+25 is locale-independent in PHP 8 but
            // drops to 17 significant digits differently across settings, and var_export
            // is the one that round-trips. A non-finite value cannot be stored in any
            // column of this schema, so NULL is the only honest thing left to write.
            return is_finite($value) ? var_export($value, true) : 'NULL';
        }

        $value = (string) $value;

        // Binary, or text with an embedded NUL: a hex literal, which both engines read.
        // SQLite has no escape sequences at all, so a NUL inside a quoted string would
        // simply truncate the value on import and nothing would say so. This schema holds
        // Arabic throughout — that is valid UTF-8 and goes through as normal quoted text.
        if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
            return "X'".bin2hex($value)."'";
        }

        return $this->quote($value);
    }

    /**
     * Quote a string for the connection's own engine, because the two disagree about the
     * backslash and getting it wrong makes the dump unrestorable rather than merely ugly.
     *
     * MySQL treats `\` as an escape character in its default mode, so it has to be
     * doubled; SQLite (and the SQL standard) has no escape character at all, so a
     * backslash is a backslash and doubling it would silently store two.
     */
    private function quote(string $value): string
    {
        if (in_array($this->driver(), ['mysql', 'mariadb'], true)) {
            return "'".strtr($value, [
                // Backslash first is not a concern here: strtr() scans the subject once
                // and never re-examines what it has already replaced.
                '\\' => '\\\\',
                "'" => "\\'",
                "\n" => '\\n',
                "\r" => '\\r',
                // Ctrl-Z ends input on a Windows console; mysqldump escapes it for the
                // same reason.
                "\x1a" => '\\Z',
            ])."'";
        }

        return "'".str_replace("'", "''", $value)."'";
    }

    private function driver(): string
    {
        return (string) DB::connection()->getDriverName();
    }

    /**
     * The header, and it is not decoration.
     *
     * `main_treasury_logs` carries the `prevent_treasury_logs_deletion` trigger. A
     * data-only dump does not contain it, so restoring these rows into a database that was
     * not freshly migrated would leave the table without the protection it is supposed to
     * have — and nothing would say so. It says so here.
     *
     * @param  array<int, string>  $tables
     */
    private function header(string $code, array $tables): string
    {
        $driver = $this->driver();

        $lines = [
            '-- Lingo / Linguaphone — logical database backup',
            '-- code:       '.$code,
            '-- generated:  '.now()->toDateTimeString(),
            '-- connection: '.$driver.' ('.DB::connection()->getDatabaseName().')',
            '-- tables:     '.count($tables),
            '--',
            '-- DATA ONLY — no schema, no triggers, no views, no stored routines, no indexes.',
            '-- This file is nothing but INSERT statements.',
            '--',
            '-- TO RESTORE:',
            '--   1. php artisan migrate:fresh   — recreates the schema, and with it the',
            '--      prevent_treasury_logs_deletion trigger on main_treasury_logs, which',
            '--      this file does NOT carry. Skip this step and that protection is gone',
            '--      with nothing to say so.',
            '--   2. import this file.',
            '--',
            '-- Importing over a database that is not freshly migrated will fail on duplicate',
            '-- keys. The `migrations` table is deliberately absent: step 1 writes it, and a',
            '-- second copy of those rows breaks the next migrate and every rollback.',
            '--',
            '-- Tables are written in alphabetical order, not dependency order, so foreign key',
            '-- checks are disabled below and restored at the end.',
            '',
        ];

        $lines[] = in_array($driver, ['mysql', 'mariadb'], true)
            ? 'SET FOREIGN_KEY_CHECKS=0;'
            : 'PRAGMA foreign_keys=OFF;';

        return implode(PHP_EOL, $lines).PHP_EOL;
    }

    private function footer(int $tables, int $rows): string
    {
        $restore = in_array($this->driver(), ['mysql', 'mariadb'], true)
            ? 'SET FOREIGN_KEY_CHECKS=1;'
            : 'PRAGMA foreign_keys=ON;';

        return PHP_EOL.$restore.PHP_EOL
            .'-- dump complete: '.$tables.' table(s), '.$rows.' row(s).'.PHP_EOL;
    }
}
