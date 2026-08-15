<?php

namespace App\Services\Accountant;

use App\Interfaces\Accountant\SystemServiceInterface;
use App\Models\AuditLog;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

/**
 * The read side of the audit trail. The write side is AuditLogger, and there is nothing
 * else — no update, no delete, by design (spec §2.3).
 */
class SystemService implements SystemServiceInterface
{
    /**
     * {@inheritDoc}
     */
    #[Override]
    public function auditLogs(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $query = AuditLog::query()
            // withTrashed on both: `users` and `branches` soft-delete, and an audit line
            // whose actor was removed last week would otherwise report a null name — the
            // one row an auditor is most likely to be looking for. The nullable FKs exist
            // so the line survives a HARD delete too; then these come back null for real.
            ->with([
                'user' => fn ($q) => $q->withTrashed(),
                'branch' => fn ($q) => $q->withTrashed(),
            ])
            // Grouped, not chained: an ungrouped orWhereNull would escape the filters
            // below it and hand every branchless row to a caller who filtered them out.
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            // By id, not created_at. The table is append-only and the key is
            // auto-incrementing, so id order IS insertion order — and unlike created_at it
            // is total, so two lines written inside the same money transaction (same
            // second) cannot swap places between page 1 and page 2.
            ->latest('id');

        // empty(), matching CachedSystemService's key normalisation exactly: an absent
        // filter and one sent as `?action=` must ask the same question, or the same
        // answer is cached twice under two keys.
        if (! empty($filters['userId'])) {
            $query->where('user_id', (int) $filters['userId']);
        }

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        return $query->paginate($perPage);
    }
}
