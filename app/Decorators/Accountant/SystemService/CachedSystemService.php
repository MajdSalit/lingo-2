<?php

namespace App\Decorators\Accountant\SystemService;

use App\Interfaces\Accountant\SystemServiceInterface;
use App\Services\Accountant\AuditLogger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * The caching layer of the system pipeline, Logged(Cached(Base)).
 *
 * The only Cached decorator in the Accountant API with no bump() helper, and the omission
 * is the design (spec §5): this interface has no write method. Every row it serves is
 * written by AuditLogger, which is undecorated and increments `audit_version` itself.
 * Adding a bump here would be a counter nobody could reach.
 */
class CachedSystemService implements SystemServiceInterface
{
    public function __construct(private SystemServiceInterface $innerService) {}

    public function auditLogs(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        // The constant, not the literal — the writer owns the key and the reader borrows
        // it, so the two cannot drift apart.
        $version = Cache::get(AuditLogger::VERSION_KEY, 1);
        $page = request()->integer('page', 1);

        // $branchId belongs in the key: the query is branch-scoped by hand and this
        // decorator is handed a different branch on successive requests under Octane.
        // Phase 1 shipped exactly that leak on the treasury keys, and here it would show
        // one branch's audit trail to another.
        //
        // Both filters are read off the key rather than hashed, per spec §5, and both are
        // normalised with the SAME emptiness test the service applies. Their alphabet is
        // finite because IndexAuditLogsRequest bounds them — an unvalidated filter
        // interpolated into a key is a caller-controlled Redis key of any length.
        $userId = empty($filters['userId']) ? 'all' : (int) $filters['userId'];
        $action = empty($filters['action']) ? 'all' : (string) $filters['action'];

        return Cache::remember(
            "audit_logs_v{$version}_{$branchId}_{$userId}_{$action}_page_{$page}_{$perPage}",
            3600,
            fn () => $this->innerService->auditLogs($filters, $branchId, $perPage)
        );
    }
}
