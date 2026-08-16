<?php

namespace App\Decorators\Accountant\ShipmentService;

use App\Decorators\Accountant\InventoryService\CachedInventoryService;
use App\Interfaces\Accountant\ShipmentServiceInterface;
use App\Models\Shipment;
use App\Models\ShipmentReceiptConfirmation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the shipment pipeline, Logged(Cached(Base)).
 *
 * Shipments share the inventory subsystem's single version counter rather than owning
 * one: a dispatch moves the source's shelf, a delivery moves the target's, and both move
 * the board this class caches. Two counters would have to be bumped in step by hand, from
 * two files, forever (spec §5.1).
 */
class CachedShipmentService implements ShipmentServiceInterface
{
    public function __construct(private ShipmentServiceInterface $innerService) {}

    /**
     * @param  string  ...$keys  version counters to orphan; defaults to the subsystem's own.
     */
    private function bump(string ...$keys): void
    {
        $keys = $keys === [] ? [CachedInventoryService::VERSION_KEY] : $keys;

        // Deferred to the OUTERMOST commit. updateStatus() moves stock, stamps the
        // shipment and books the treasury inside one transaction, and bumping inside it
        // would publish a new version key while the write is still uncommitted — a
        // concurrent reader would then repopulate the cache from pre-commit state under
        // that new key and serve it for the full hour. afterCommit() also drops the bump
        // on rollback, which matters more here than anywhere: a dispatch that exceeds
        // available stock rolls back after the movements have already been attempted.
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

    public function list(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(CachedInventoryService::VERSION_KEY, 1);
        $page = request()->integer('page', 1);

        // Both filters are read off the key rather than hashed, per spec §5.1, and both
        // are normalised with the SAME emptiness test the service applies — otherwise an
        // absent branchId and a `branchId=` sent empty would ask one question and cache
        // it under two keys.
        //
        // The branch is a FILTER here, not the caller's branch: the board is deliberately
        // cross-branch (spec §2.2), so two accountants sending identical filters are
        // asking an identical question and may share an entry. What must never share one
        // is Aleppo's filtered board with Damascus's, which is precisely what this key
        // separates.
        $branch = empty($filters['branchId']) ? 'all' : (int) $filters['branchId'];
        $status = empty($filters['status']) ? 'all' : (string) $filters['status'];

        return Cache::remember("shipments_v{$version}_{$branch}_{$status}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->list($filters, $perPage));
    }

    public function create(array $data, int $branchId, int $employeeId): Shipment
    {
        $result = $this->innerService->create($data, $branchId, $employeeId);
        // A new shipment is `pending` and moves no stock, but it is on the board the
        // moment it exists — and the target branch is watching that board for it.
        $this->bump();

        return $result;
    }

    public function updateStatus(int $id, string $newStatus, int $branchId, int $employeeId): Shipment
    {
        $result = $this->innerService->updateStatus($id, $newStatus, $branchId, $employeeId);
        // The write that most needs the subsystem-wide counter: one call changes the
        // board, the source's shelf, the target's shelf and — through the treasury
        // pipeline, which bumps its own counter — the day's expenses.
        $this->bump();

        return $result;
    }

    public function confirmReceipt(array $data, int $branchId, int $employeeId): ShipmentReceiptConfirmation
    {
        $result = $this->innerService->confirmReceipt($data, $branchId, $employeeId);
        // Nothing this decorator caches changes: a confirmation writes its own row and
        // leaves the shipment untouched (spec §2.10), and no endpoint reads confirmations
        // back yet. Bumped anyway, and deliberately — a receipt is the event a clerk
        // expects the shipping board to reflect, so if a read is ever added it is already
        // invalidated, and the cost of being wrong in this direction is one cache miss
        // against an hour of a board that silently disagrees with the counter.
        $this->bump();

        return $result;
    }
}
