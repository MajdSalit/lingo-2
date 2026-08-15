<?php

namespace App\Services\Accountant;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Who did what, from where — one line per sensitive operation, written explicitly at the
 * call sites spec §2.3 fixes rather than by a model observer. The contract's `action`
 * values are intents (`reverse_transaction`), and an observer only ever sees that a row
 * appeared: RECORD_TRANSACTION and REVERSE_TRANSACTION both insert one main_treasury_logs
 * row and are indistinguishable from underneath.
 *
 * Undecorated and without an interface, the same treatment InventoryMovementService and
 * FileStorageService get. It is shared internals, not an API surface, and an interface
 * would invite a Cached() layer around a write path. Laravel resolves the concrete class
 * on its own, so it needs no binding in AppServiceProvider either.
 *
 * The one thing every caller is allowed to assume: **record() does not throw.** It is
 * called from inside treasury, payroll and student-finance transactions, and a log line
 * that cannot be written must not roll back the payment it was describing. A missing
 * audit row is a gap in the trail; a rolled-back payment is a customer at the counter.
 */
class AuditLogger
{
    /**
     * Bumped HERE rather than in a Cached decorator — the one place this phase breaks the
     * "writes bump in the decorator" shape (spec §5), and the reason is that this class
     * deliberately has no decorator. CachedSystemService reads the same constant rather
     * than repeating the string: a typo in one of two copies would serve an hour-stale
     * audit page with nothing to catch it.
     */
    public const VERSION_KEY = 'audit_version';

    /**
     * Record one line of the trail, and orphan the cached pages that no longer show it.
     *
     * @param  string  $action  one of App\Enums\AuditAction — the model casts the column,
     *                          so anything else raises ValueError and is swallowed below
     * @param  string  $entityName  'TreasuryTransactions', as the contract spells it
     * @param  string|null  $entityId  a primary key or a code; the log records whatever the
     *                                 operation was addressed by
     * @return AuditLog|null null when the line could not be written — never an exception
     */
    public function record(string $action, string $entityName, ?string $entityId = null, array $metadata = []): ?AuditLog
    {
        try {
            // Both nullable, and neither may be assumed: a console command, a queued job
            // or the scheduler has no authenticated user at all, and a user may exist
            // without an employee profile. auth()->user() rather than an injected actor
            // because the callers are money operations that already carry an
            // $employeeId — asking them for the user as well would change six signatures
            // to say something the guard already knows.
            $user = auth()->user();
            $employee = $user?->employee;

            $log = AuditLog::create([
                'user_id' => $user?->id,
                'employee_id' => $employee?->id,
                'branch_id' => $employee?->branch_id,
                'action' => $action,
                'entity_name' => $entityName,
                'entity_id' => $entityId,
                // Read at call time, never resolved in the constructor and kept on the
                // instance. The app runs under Octane/RoadRunner, where this service
                // outlives the request that first built it — a cached IP is the previous
                // caller's, stamped onto the next caller's audit row. Null off a console
                // call, which has no REMOTE_ADDR.
                'ip_address' => request()->ip(),
                // null rather than an empty JSON object, so "nothing was recorded" and
                // "an empty payload was recorded" stay distinguishable.
                'metadata' => $metadata === [] ? null : $metadata,
            ]);

            $this->bump();

            return $log;
        } catch (\Throwable $e) {
            // \Throwable, NOT \Exception, and this is the whole point of the guard. The
            // likeliest failure is an action outside AuditAction: the model casts the
            // column, so an unknown value raises ValueError — an Error, not an Exception.
            // A catch (\Exception) would let exactly that one escape into the treasury
            // transaction the line was describing and roll back a payment over a typo.
            //
            // Nothing is retried and nothing is rethrown. A ValueError never reached the
            // database, and a driver-level failure rolls back only its own statement on
            // both MySQL and SQLite, so the caller's transaction is intact either way.
            try {
                Log::error('[AuditLogger] FAILED to record '.$action.' on '.$entityName
                    .' #'.($entityId ?? 'n/a').'. The operation itself was NOT affected. Error: '.$e->getMessage());
            } catch (\Throwable) {
                // A logger that cannot log is still not a reason to roll back a payment.
            }

            return null;
        }
    }

    private function bump(): void
    {
        // Deferred to the OUTERMOST commit. record() runs inside the money operation's own
        // DB::transaction, and bumping there would publish a new version key while the row
        // is still uncommitted — a concurrent reader would repopulate the cache from
        // pre-commit state under that new key and serve it for the full hour. afterCommit()
        // also drops the bump when the operation rolls back, which is exactly right: the
        // audit row rolls back with it. With no transaction open it runs immediately.
        DB::afterCommit(function () {
            // This closure runs from Connection::commit(), long after record() has
            // returned — so the try/catch up there cannot see it, and an unreachable cache
            // would throw out of the caller's DB::transaction(). The money is already
            // committed at that point, so it could not roll anything back; it would just
            // turn a successful payment into a 500. Guarded here for the same reason.
            try {
                // increment() on a missing key lands on 1, which equals the read default in
                // CachedSystemService — so the first write would silently fail to
                // invalidate. add() first, with the TTL, moves the counter off the default.
                Cache::add(self::VERSION_KEY, 1, 3600);
                Cache::increment(self::VERSION_KEY);
            } catch (\Throwable $e) {
                Log::error('[AuditLogger] recorded the line but could not bump '
                    .self::VERSION_KEY.'; audit reads may be stale for up to an hour. Error: '.$e->getMessage());
            }
        });
    }
}
