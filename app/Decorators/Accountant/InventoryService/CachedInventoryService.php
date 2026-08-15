<?php

namespace App\Decorators\Accountant\InventoryService;

use App\Interfaces\Accountant\InventoryServiceInterface;
use App\Models\InventoryAdjustment;
use App\Models\InventorySupplyRequest;
use App\Models\StudentDeliverable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the inventory pipeline, Logged(Cached(Base)).
 *
 * Three reads are cached and every write orphans them through one version counter. The
 * shape is CachedTreasuryService's, deliberately down to the bump() helper: this phase
 * exists partly to stop re-deriving an invalidation idiom that Phase 1 got wrong twice.
 */
class CachedInventoryService implements InventoryServiceInterface
{
    /**
     * ONE counter for the whole subsystem, bumped by every write in BOTH inventory
     * services — CachedShipmentService references this same constant rather than
     * repeating the string, because a typo in one of two copies is a silent leak of
     * stale stock figures with nothing to catch it (spec §5.1).
     *
     * The over-invalidation is the design, not a shortcut: delivering a shipment changes
     * main stock, branch stock, the shipping board AND the reconciliation view in one
     * transaction, and four counters kept in step by hand is exactly the bug class this
     * phase has spent ten tasks avoiding.
     */
    public const VERSION_KEY = 'inventory_version';

    public function __construct(private InventoryServiceInterface $innerService) {}

    /**
     * @param  string  ...$keys  version counters to orphan; defaults to the subsystem's own.
     */
    private function bump(string ...$keys): void
    {
        $keys = $keys === [] ? [self::VERSION_KEY] : $keys;

        // Deferred to the OUTERMOST commit. Writes here run inside the base service's own
        // DB::transaction, and bumping inside it would publish a new version key while
        // the write is still uncommitted — a concurrent reader would then repopulate the
        // cache from pre-commit state under that new key and serve it for the full hour.
        // afterCommit() also drops the bump on rollback, and runs the callback
        // immediately when no transaction is open, so the simple case is unchanged.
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

    /**
     * The only read here with no branch in its key, and the exception that proves the
     * rule: mainStock() takes no branch and resolves the warehouse from
     * `branches.is_main_warehouse`, so every caller in the institute is asking the
     * identical question and must get the identical answer. Adding the caller's branch
     * would not isolate anything — it would just cache the same payload once per branch.
     */
    public function mainStock(): array
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        return Cache::remember("inventory_main_v{$version}", 3600,
            fn () => $this->innerService->mainStock());
    }

    public function branchStock(int $branchId): array
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        // $branchId belongs in the key. Reads are cross-branch by design (spec §2.2), so
        // this decorator is handed a different branch on successive requests from the
        // same accountant — without the branch in the key, Damascus is served Aleppo's
        // shelf. Phase 1 shipped exactly that leak on the treasury keys.
        return Cache::remember("inventory_branch_v{$version}_{$branchId}", 3600,
            fn () => $this->innerService->branchStock($branchId));
    }

    public function createRequest(array $data, int $branchId, int $employeeId): InventorySupplyRequest
    {
        $result = $this->innerService->createRequest($data, $branchId, $employeeId);
        // A pending request moves no stock, but it does move mainStock()'s
        // pending_branch_requests card — which is the one number the warehouse is
        // watching to know there is work waiting.
        $this->bump();

        return $result;
    }

    public function updateRequest(int $id, array $data, int $branchId): InventorySupplyRequest
    {
        $result = $this->innerService->updateRequest($id, $data, $branchId);
        $this->bump();

        return $result;
    }

    public function cancelRequest(int $id, int $branchId): InventorySupplyRequest
    {
        $result = $this->innerService->cancelRequest($id, $branchId);
        $this->bump();

        return $result;
    }

    public function actionRequest(int $id, array $data, int $branchId, int $employeeId): InventorySupplyRequest
    {
        $result = $this->innerService->actionRequest($id, $data, $branchId, $employeeId);
        // Approving also creates a pending shipment in the same transaction, so this one
        // write orphans the shipping board as well as the request counts — which is what
        // a single subsystem counter buys.
        $this->bump();

        return $result;
    }

    public function adjust(array $data, int $branchId, int $employeeId): InventoryAdjustment
    {
        $result = $this->innerService->adjust($data, $branchId, $employeeId);
        $this->bump();

        return $result;
    }

    public function reconciliation(int $branchId): Collection
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        // Branch-keyed for the same reason as branchStock(): the query is branch-scoped
        // by hand and the argument changes between requests on one connection.
        return Cache::remember("inventory_reconciliation_v{$version}_{$branchId}", 3600,
            fn () => $this->innerService->reconciliation($branchId));
    }

    public function applyReconciliation(array $data, int $branchId, int $employeeId): int
    {
        $result = $this->innerService->applyReconciliation($data, $branchId, $employeeId);
        // Bumps even when `apply` is false and nothing moved: recording an open count is
        // precisely what GET /inventory/reconciliation reports, so the accountant who
        // just submitted the count would otherwise stare at an empty list (spec §2.7).
        $this->bump();

        return $result;
    }

    public function claimDeliverable(int $studentId, array $data, int $branchId, int $employeeId): StudentDeliverable
    {
        $result = $this->innerService->claimDeliverable($studentId, $data, $branchId, $employeeId);
        // Moves stock AND active_loans_count on branchStock() when the item is returnable.
        $this->bump();

        return $result;
    }
}
