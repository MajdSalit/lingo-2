<?php

namespace App\Decorators\Accountant\StaffFeedService;

use App\Interfaces\Accountant\StaffFeedServiceInterface;
use App\Models\StaffTask;
use App\Services\Accountant\StaffNotifier;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the staff-feed pipeline, Logged(Cached(Base)).
 *
 * One counter for both reads (spec §5): notifications and tasks are one screen, and a
 * counter each would have to be bumped in step by hand from two places forever. It is
 * `StaffNotifier::VERSION_KEY`, borrowed rather than redeclared — most of what invalidates
 * this cache is written outside this pipeline altogether, by the stock movement or the
 * refused claim that generated the notification, so the writer owns the key and this
 * reader borrows it. The same arrangement CachedSystemService has with AuditLogger, and
 * for the same reason.
 */
class CachedStaffFeedService implements StaffFeedServiceInterface
{
    public function __construct(private StaffFeedServiceInterface $innerService) {}

    private function bump(): void
    {
        // Deferred to the OUTERMOST commit, so a status change that rolls back does not
        // orphan a page that still reflects reality. With no transaction open it runs
        // immediately.
        DB::afterCommit(function () {
            // This closure runs from Connection::commit(), after the call below has
            // already returned, so a try/catch around the call could not see it — and an
            // unreachable cache would throw out of a transaction that has already
            // committed, turning a successful write into a 500.
            try {
                // increment() on a missing key lands on 1, which equals the read default
                // below — so the first write would silently fail to invalidate. add()
                // first, with the TTL, moves the counter off that default.
                Cache::add(StaffNotifier::VERSION_KEY, 1, 3600);
                Cache::increment(StaffNotifier::VERSION_KEY);
            } catch (\Throwable) {
                // StaffNotifier logs the same failure on its own side; a stale feed is not
                // a reason to fail a task the accountant has already ticked off.
            }
        });
    }

    public function notifications(int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(StaffNotifier::VERSION_KEY, 1);
        $page = request()->integer('page', 1);

        // $branchId belongs in the key and is the whole of what varies: this is the
        // caller's own inbox, and under Octane this decorator is handed a different branch
        // on successive requests. Phase 1 shipped exactly that leak on the treasury keys,
        // and here it would show one branch's feed to another.
        return Cache::remember(
            "staff_feed_v{$version}_{$branchId}_notifications_page_{$page}_{$perPage}",
            3600,
            fn () => $this->innerService->notifications($branchId, $perPage)
        );
    }

    public function tasks(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(StaffNotifier::VERSION_KEY, 1);
        $page = request()->integer('page', 1);

        // Read off the key rather than hashed, per spec §5, and normalised with the SAME
        // emptiness test the service applies — otherwise an absent status and one sent as
        // `?status=` would ask one question and cache it under two keys. Its alphabet is
        // finite because IndexStaffTasksRequest bounds it; an unvalidated filter
        // interpolated into a key is a caller-controlled Redis key of any length.
        $status = empty($filters['status']) ? 'all' : (string) $filters['status'];

        return Cache::remember(
            "staff_feed_v{$version}_{$branchId}_tasks_{$status}_page_{$page}_{$perPage}",
            3600,
            fn () => $this->innerService->tasks($filters, $branchId, $perPage)
        );
    }

    public function updateTaskStatus(int $id, string $status, int $branchId): StaffTask
    {
        $result = $this->innerService->updateTaskStatus($id, $status, $branchId);
        // The task list is filtered by status, so one tick moves the row between two
        // cached pages — and the unfiltered page shows the new status too.
        $this->bump();

        return $result;
    }
}
