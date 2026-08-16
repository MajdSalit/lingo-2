<?php

namespace App\Decorators\Accountant\TreasuryService;

use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CachedTreasuryService implements TreasuryServiceInterface
{
    public function __construct(private TreasuryServiceInterface $innerService) {}

    /**
     * @param  string  ...$keys  version counters to orphan; defaults to the treasury's own.
     */
    private function bump(string ...$keys): void
    {
        $keys = $keys === [] ? ['treasury_version'] : $keys;

        // Deferred to the OUTERMOST commit. Callers such as recordPayment() wrap
        // record() in their own DB::transaction, and bumping inside it would publish a
        // new version key while the write is still uncommitted — a concurrent reader
        // would then repopulate the cache from pre-commit state under that new key and
        // serve it for the full hour. afterCommit() also drops the bump on rollback,
        // and runs the callback immediately when no transaction is open, so the simple
        // case is unchanged.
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

    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('treasury_version', 1);
        $page = request()->integer('page', 1);
        // $branchId belongs in the key: the underlying query is branch-scoped, so two
        // branches asking the same question get different answers and must not share
        // an entry. Without it one accountant is served another branch's vouchers.
        $key = 'treasury_txns_v'.$version."_{$branchId}_".md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->transactions($branchId, $filters, $perPage));
    }

    public function dailyStats(int $branchId, string $date): array
    {
        $version = Cache::get('treasury_version', 1);

        return Cache::remember("treasury_stats_v{$version}_{$branchId}_{$date}", 3600,
            fn () => $this->innerService->dailyStats($branchId, $date));
    }

    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $result = $this->innerService->record($branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog
    {
        $result = $this->innerService->reverse($logId, $employeeId, $reason);

        // Both counters. A reversal of a student payment moves student_course.paid and
        // student_fines.paid_amount, which dues(), statement() and receipt() all read —
        // bumping only the treasury's counter left the Accountant's student screens
        // serving pre-reversal figures for the full hour.
        $this->bump('treasury_version', 'student_finance_version');

        return $result;
    }

    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure
    {
        // Not cached, and it bumps: a closure is a read-your-own-write moment for the
        // cashier, who is standing at the drawer looking at the discrepancy.
        $result = $this->innerService->close($branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    /**
     * Delegated uncached, and it does not bump: the count is an answer about ONE cashier's
     * hand at one moment, keyed by a number they typed, and it writes nothing for a cached
     * page to be stale about. Cached, a recount after finding the missing note would be
     * served the first count's verdict for the full hour.
     */
    public function verifyClosure(float $countedUsd, int $branchId): array
    {
        return $this->innerService->verifyClosure($countedUsd, $branchId);
    }

    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('treasury_version', 1);
        $page = request()->integer('page', 1);
        // Branch-keyed for the same reason as transactions() above.
        $key = 'treasury_serials_v'.$version."_{$branchId}_".md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->serials($branchId, $filters, $perPage));
    }
}
