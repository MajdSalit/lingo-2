<?php

namespace Tests\Unit\Services\Accountant;

use App\Decorators\Accountant\SystemService\CachedSystemService;
use App\Enums\AuditAction;
use App\Interfaces\Accountant\SystemServiceInterface;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\Accountant\AuditLogger;
use App\Services\Accountant\SystemService;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use ValueError;

/**
 * The audit writer. Everything asserted here is a promise the money path is allowed to
 * rely on: record() writes who/what/where, it bumps the counter that orphans the cached
 * read, it defers that bump to the commit — and above all it **does not throw**, whatever
 * happens to it, because it is called from inside treasury and payroll transactions.
 */
class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    private Branch $damascus;

    private User $user;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->user = User::factory()->create(['first_name' => 'Rana', 'middle_name' => 'S', 'last_name' => 'Haddad']);
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->damascus->id,
        ]);
    }

    private function logger(): AuditLogger
    {
        return new AuditLogger;
    }

    /** Sign the actor in the way an authenticated request does. */
    private function signIn(?User $user = null): void
    {
        Sanctum::actingAs($user ?? $this->user);
    }

    /** Put a request carrying a specific caller IP in front of the logger. */
    private function requestFrom(string $ip): void
    {
        $this->app->instance('request', Request::create(
            '/api/accountant/treasury/transactions', 'POST', server: ['REMOTE_ADDR' => $ip]
        ));
    }

    // ---- what a line carries -----------------------------------------------------------

    public function test_a_recorded_line_carries_the_actor_their_branch_the_action_and_the_ip(): void
    {
        $this->signIn();
        $this->requestFrom('192.168.10.44');

        $log = $this->logger()->record(
            AuditAction::REVERSE_TRANSACTION->value,
            'TreasuryTransactions',
            '77',
            ['reason' => 'قيد مكرر', 'amount' => 15000]
        );

        $this->assertNotNull($log);
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame($this->employee->id, $log->employee_id);
        $this->assertSame($this->damascus->id, $log->branch_id);
        $this->assertSame(AuditAction::REVERSE_TRANSACTION, $log->action);
        $this->assertSame('TreasuryTransactions', $log->entity_name);
        $this->assertSame('77', $log->entity_id);
        $this->assertSame('192.168.10.44', $log->ip_address);
        // assertEquals, not assertSame: MySQL's JSON type normalises key order on the
        // way back out, so an order-sensitive comparison would pass on SQLite and fail
        // on MySQL.
        $this->assertEquals(['reason' => 'قيد مكرر', 'amount' => 15000], $log->fresh()->metadata);
        // created_at is stamped in memory without a refresh — the reason the model uses
        // UPDATED_AT = null rather than $timestamps = false.
        $this->assertNotNull($log->created_at);
    }

    /**
     * A scheduled or console caller has no user, no employee and no branch. All three
     * columns are nullable for exactly this, and §4.1 hands those rows to every branch —
     * an audit trail with holes where nobody was signed in is not an audit trail.
     */
    public function test_a_console_caller_leaves_a_line_with_no_actor_and_no_branch(): void
    {
        $log = $this->logger()->record(AuditAction::CREATE_BACKUP->value, 'DatabaseBackups', 'BK-20260815-001');

        $this->assertNotNull($log);
        $this->assertNull($log->user_id);
        $this->assertNull($log->employee_id);
        $this->assertNull($log->branch_id);
        $this->assertNull($log->metadata);
    }

    /** A user without an employee profile is still an actor; only the branch is unknown. */
    public function test_a_user_with_no_employee_profile_is_recorded_without_a_branch(): void
    {
        $this->signIn(User::factory()->create());

        $log = $this->logger()->record(AuditAction::CREATE_USER->value, 'Users', '9');

        $this->assertNotNull($log);
        $this->assertNotNull($log->user_id);
        $this->assertNull($log->employee_id);
        $this->assertNull($log->branch_id);
    }

    // ---- the guarantee: it never throws into the money path -----------------------------

    /**
     * Pins the reason record() catches \Throwable rather than \Exception. If this ever
     * fails — if the cast starts raising something catchable as an Exception — the guard
     * below is wider than it needs to be, which is fine; a catch (\Exception) would be
     * *narrower* than it needs to be, which loses a payment.
     */
    public function test_an_action_outside_the_enum_raises_a_value_error_which_is_not_an_exception(): void
    {
        $this->expectException(ValueError::class);

        AuditLog::create([
            'action' => 'not_a_real_action',
            'entity_name' => 'TreasuryTransactions',
        ]);
    }

    /**
     * The case the whole class exists for. The audit write fails inside the transaction
     * of the operation it was describing; the operation must land anyway.
     */
    public function test_a_failed_audit_write_does_not_break_the_operation_it_was_describing(): void
    {
        $this->signIn();
        $result = 'the logger threw';

        DB::transaction(function () use (&$result) {
            // Stands in for the money write — the row the caller's transaction exists to
            // commit. The suite's own transaction makes this a savepoint, so what is
            // asserted below is that the closure ran to completion and the row is there.
            $written = Branch::factory()->create(['name' => 'Aleppo']);

            $result = $this->logger()->record('not_a_real_action', 'TreasuryTransactions', (string) $written->id);
        });

        $this->assertNull($result, 'record() must answer null rather than throw');
        $this->assertDatabaseHas('branches', ['name' => 'Aleppo']);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    /** The same guarantee for an ordinary exception: the guard is not action-specific. */
    public function test_a_line_the_model_cannot_serialise_does_not_break_the_caller(): void
    {
        $this->signIn();

        // NAN has no JSON representation, so the metadata cast refuses — a plain
        // Exception this time rather than the ValueError above, which is the other half
        // of what catch (\Throwable) has to cover.
        $log = $this->logger()->record(
            AuditAction::CLOSE_TREASURY->value, 'TreasuryClosures', '1', ['variance' => NAN]
        );

        $this->assertNull($log);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    // ---- Octane ------------------------------------------------------------------------

    /**
     * One logger instance serving two requests, which is exactly what Octane does: the
     * container is not rebuilt between them. An IP resolved once in the constructor and
     * kept on the instance would stamp the first caller's address onto the second
     * caller's audit row — and an audit row naming the wrong machine is worse than one
     * naming none.
     */
    public function test_the_ip_is_read_at_call_time_so_one_request_cannot_inherit_anothers(): void
    {
        $this->signIn();
        $logger = $this->logger();

        $this->requestFrom('10.0.0.7');
        $first = $logger->record(AuditAction::RECORD_TRANSACTION->value, 'TreasuryTransactions', '1');

        $this->requestFrom('10.0.0.9');
        $second = $logger->record(AuditAction::RECORD_TRANSACTION->value, 'TreasuryTransactions', '2');

        $this->assertSame('10.0.0.7', $first?->ip_address);
        $this->assertSame('10.0.0.9', $second?->ip_address);
    }

    // ---- the version counter ------------------------------------------------------------

    /**
     * The transaction here is what makes the deferral observable. Under RefreshDatabase
     * the suite's own outermost transaction is discounted — Laravel swaps in a testing
     * DatabaseTransactionsManager that runs a callback registered at that level straight
     * away — so a record() called bare would bump immediately and prove nothing about
     * when. Inside a real transaction it behaves exactly as it does in production.
     */
    public function test_recording_a_line_bumps_the_audit_version_only_once_the_operation_commits(): void
    {
        $this->signIn();

        $this->assertNull(Cache::get(AuditLogger::VERSION_KEY));

        DB::transaction(function () {
            $this->logger()->record(AuditAction::RECORD_PAYMENT->value, 'StudentPayments', '3');

            $this->assertNull(Cache::get(AuditLogger::VERSION_KEY),
                'the bump must wait for the commit — a reader that repopulates from pre-commit state caches it for an hour');
        });

        // 2, not 1: increment() on a missing key lands on 1, which is the read default,
        // so the add() first is what makes the very first write invalidate anything.
        $this->assertSame(2, (int) Cache::get(AuditLogger::VERSION_KEY));
    }

    public function test_a_rolled_back_operation_leaves_no_line_and_no_bump(): void
    {
        $this->signIn();

        try {
            DB::transaction(function () {
                $this->logger()->record(AuditAction::ADJUST_TRANSACTION->value, 'TreasuryTransactions', '5');

                throw new RuntimeException('the operation failed after the line was written');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertNull(Cache::get(AuditLogger::VERSION_KEY),
            'a rolled-back operation must not orphan a cache entry describing something that never happened');
    }

    /**
     * End to end: the undecorated writer orphans the decorated reader. This is the join
     * spec §5 calls out as the one place the phase breaks the "writes bump in the Cached
     * decorator" shape, so it is asserted rather than assumed.
     */
    public function test_a_new_line_orphans_the_cached_audit_page(): void
    {
        $this->signIn();
        $service = new CachedSystemService(new SystemService);

        $this->logger()->record(AuditAction::RECORD_PAYMENT->value, 'StudentPayments', '1');

        $this->assertSame(1, $service->auditLogs([], $this->damascus->id)->total());

        // Written around the logger, so nothing bumps. The stale page that follows is
        // what proves the cache is real — without it the last assertion could pass on a
        // decorator that caches nothing at all.
        AuditLog::create([
            'branch_id' => $this->damascus->id,
            'action' => AuditAction::RECORD_PAYMENT->value,
            'entity_name' => 'StudentPayments',
            'entity_id' => '2',
        ]);

        $this->assertSame(1, $service->auditLogs([], $this->damascus->id)->total());

        $this->logger()->record(AuditAction::RECORD_PAYMENT->value, 'StudentPayments', '3');

        $this->assertSame(3, $service->auditLogs([], $this->damascus->id)->total());
    }

    /**
     * Phase 1 shipped a live cross-branch leak by leaving the branch out of a cache key,
     * and one accountant was served another branch's vouchers. The inner service is a
     * mock here on purpose: with a real one the query would separate the branches by
     * itself and the key could be wrong without anything failing.
     */
    public function test_one_branch_is_never_served_anothers_cached_audit_page(): void
    {
        $inner = Mockery::mock(SystemServiceInterface::class);
        $inner->shouldReceive('auditLogs')->twice()->andReturn(new LengthAwarePaginator([], 0, 15));

        $service = new CachedSystemService($inner);

        $service->auditLogs([], 1);
        $service->auditLogs([], 2);   // same question, other branch => must miss

        $this->addToAssertionCount(1);
    }

    public function test_two_identical_reads_hit_the_inner_service_once_and_a_filtered_one_misses(): void
    {
        $inner = Mockery::mock(SystemServiceInterface::class);
        $inner->shouldReceive('auditLogs')->twice()->andReturn(new LengthAwarePaginator([], 0, 15));

        $service = new CachedSystemService($inner);

        $service->auditLogs([], 1);
        $service->auditLogs([], 1);                                        // served from cache
        $service->auditLogs(['action' => AuditAction::CLOSE_TREASURY->value], 1);   // different key

        $this->addToAssertionCount(1);
    }

    // ---- append-only ---------------------------------------------------------------------

    /**
     * The append-only property, held by convention and by this test rather than by a
     * second driver-guarded MySQL trigger (spec §2.3).
     *
     * The scan is deliberately coarse: any file under app/ that names the MODEL must not
     * contain a mutating verb at all, even one aimed at something else. A false positive
     * costs a reviewer a minute; a false negative costs the trail. The word boundary is
     * what keeps it to those files — AuditLogger, AuditLogResource and
     * IndexAuditLogsRequest are longer words and only get pulled in when they import the
     * model, which is exactly when they are worth scanning.
     */
    public function test_no_code_path_under_app_can_update_or_delete_an_audit_line(): void
    {
        $verbs = ['->update(', '->delete(', '->forceDelete(', '::destroy(', '->truncate(', '->restore('];
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            if (! preg_match('/\bAuditLog\b/', $contents)) {
                continue;
            }

            foreach ($verbs as $verb) {
                if (str_contains($contents, $verb)) {
                    $offenders[] = str_replace(base_path().'/', '', $file->getPathname()).' contains '.$verb;
                }
            }
        }

        $this->assertSame([], $offenders, 'audit_logs is append-only: '.implode(', ', $offenders));
    }

    public function test_the_audit_table_can_neither_be_updated_nor_soft_deleted(): void
    {
        $this->assertTrue(Schema::hasColumn('audit_logs', 'created_at'));
        $this->assertFalse(Schema::hasColumn('audit_logs', 'updated_at'),
            'a log line is never edited, so there is nothing for an updated_at to mean');
        $this->assertFalse(Schema::hasColumn('audit_logs', 'deleted_at'));

        $this->assertNull(AuditLog::UPDATED_AT);
        $this->assertNotContains(
            SoftDeletes::class,
            class_uses_recursive(AuditLog::class)
        );
    }
}
