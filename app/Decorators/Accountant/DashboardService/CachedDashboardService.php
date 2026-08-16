<?php

namespace App\Decorators\Accountant\DashboardService;

use App\Interfaces\Accountant\DashboardServiceInterface;
use App\Models\DashboardActivityDismissal;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the dashboard pipeline, Logged(Cached(Base)).
 *
 * Two reads and one write, on the shape CachedRegistrationReceiptService established —
 * down to the bump() helper, because this phase exists partly to stop re-deriving an
 * invalidation idiom that Phase 1 got wrong twice.
 *
 * **The keys carry the EMPLOYEE as well as the branch, and that is the whole point of
 * this file.** A dismissal is per-person (spec §2.8): if two colleagues at one branch
 * shared an activities key, one of them hiding a card would hide it from the other for
 * the next hour, and the audit trail would appear to have lost a line. `tasks()`'s
 * `direction=sent` key had to make the same distinction in Task 5, for the same reason —
 * two people at one counter asking about their own work are asking different questions.
 *
 * `overview()` is keyed on the branch alone. It reads nothing per-person, and a second
 * employee id in that key would just halve the hit rate.
 */
class CachedDashboardService implements DashboardServiceInterface
{
    /** This subsystem's counter, named once so a typo cannot silently stop invalidating. */
    public const VERSION_KEY = 'dashboard_version';

    public function __construct(private DashboardServiceInterface $innerService) {}

    /**
     * @param  string  ...$keys  version counters to orphan; defaults to the subsystem's own.
     */
    private function bump(string ...$keys): void
    {
        $keys = $keys === [] ? [self::VERSION_KEY] : $keys;

        // Deferred to the OUTERMOST commit (spec §5). Bumping inside an open transaction
        // publishes a new version key while the write is still uncommitted, and a
        // concurrent reader would then repopulate the cache from pre-commit state under
        // that new key and serve it for the full hour. afterCommit() also drops the bump
        // on rollback, and runs the callback immediately when no transaction is open, so
        // the simple case is unchanged.
        DB::afterCommit(function () use ($keys) {
            foreach ($keys as $key) {
                // increment() on a missing key lands on 1, which equals the read default
                // below — so the first write would silently fail to invalidate. add()
                // first, with the TTL, guarantees the counter moves off the default.
                Cache::add($key, 1, 3600);
                Cache::increment($key);
            }
        });
    }

    public function overview(int $branchId, string $timeframe = 'month'): array
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        // The branch comes from the ARGUMENT, not from the request: the queries are
        // branch-scoped by hand and this decorator is handed a different branch on
        // successive requests on one Octane worker. Phase 1 shipped exactly that leak on
        // the treasury keys.
        //
        // The timeframe is interpolated rather than hashed because its alphabet is
        // finite — IndexDashboardOverviewRequest bounds it and the service normalises
        // anything else to 'month', so no caller can mint keys at will.
        $key = "dashboard_overview_v{$version}_{$branchId}_{$timeframe}";

        return Cache::remember($key, 3600, fn () => $this->innerService->overview($branchId, $timeframe));
    }

    public function activities(array $filters, int $branchId, int $employeeId, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(self::VERSION_KEY, 1);
        $page = request()->integer('page', 1);

        // empty(), the SAME normalisation the base service applies to the same filter:
        // an absent `action` and one sent as `?action=` ask one question and must not be
        // cached twice under two keys. Bounded by the FormRequest's Rule::in, so it is
        // safe to read off the key rather than hashed (spec §5).
        $action = empty($filters['action']) ? 'all' : (string) $filters['action'];

        // The employee id is in the key because the DISMISSAL SET IS THEIRS. Drop it and
        // one accountant's dismissal silently censors their colleague's dashboard.
        $key = "dashboard_activities_v{$version}_{$branchId}_{$employeeId}_{$action}_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->activities($filters, $branchId, $employeeId, $perPage));
    }

    public function dismissActivity(int $auditLogId, int $employeeId, int $branchId): DashboardActivityDismissal
    {
        $result = $this->innerService->dismissActivity($auditLogId, $employeeId, $branchId);

        // One counter, not three. A dismissal writes exactly one row in one table that
        // only this subsystem reads (spec §2.8) — it moves no money, changes no stock and
        // touches no audit line, so bumping `audit_version` here would throw away the
        // `GET /system/audit-logs` pages of every employee at every branch to hide one
        // card from one person.
        //
        // The cost of the single counter is that it orphans the OVERVIEW too, whose
        // numbers a dismissal cannot change. Accepted: the alternative is a second
        // counter for a page that is recomputed in a handful of aggregates, and one
        // counter per subsystem is this codebase's documented shape.
        $this->bump();

        return $result;
    }
}
