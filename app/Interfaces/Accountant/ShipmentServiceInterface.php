<?php

namespace App\Interfaces\Accountant;

use App\Models\Shipment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Stock in motion: the list, the dispatch note, and the status ladder that moves the
 * units (endpoints 7-9 of the inventory folder).
 *
 * Deliberately separate from InventoryServiceInterface even though both write stock. The
 * two share InventoryMovementService — the undecorated primitive that owns the lock order
 * — rather than one depending on the other, because a service depending on a decorated
 * interface that also wraps it is a cycle the container cannot build (spec §5).
 *
 * Branch handling is EXPLICIT (spec §2.2): none of these models use BelongsToBranch, so
 * every method takes the caller's `$branchId` and decides for itself what it permits.
 * Reads are cross-branch on purpose; a write must come from the side of the transfer the
 * operation belongs to — dispatch from the source, delivery from the target, cancellation
 * from either.
 *
 * Signatures are final. Task 8 writes the Cached/Logged decorators once against this
 * interface, and a method whose shape moves afterwards is a method those layers silently
 * stop covering.
 */
interface ShipmentServiceInterface
{
    /**
     * Shipments newest first, optionally narrowed to a status and to a branch — matching
     * EITHER side of the transfer, because a branch cares equally about what it is
     * sending and what is coming to it.
     *
     * Any branch may read any other's; that is the point of a shipping board.
     *
     * @param  array{status?: string|null, branchId?: int|string|null}  $filters
     */
    public function list(array $filters, int $perPage = 15): LengthAwarePaginator;

    /**
     * Raise a shipment out of the caller's branch. Nothing moves yet — a new shipment is
     * `pending`, and it is the transition to `in_transit` that touches stock.
     *
     * `transfer_type` is derived from the two branches' `is_main_warehouse` flags and
     * `items_value_usd` is recomputed from the lines; neither is accepted from the body.
     *
     * @param  array{targetBranchId?: int, sourceBranchId?: int|null, shippingFeeUSD?: float|null, carrier?: string|null, trackingNo?: string|null, itemsSummary?: string|null, items?: array<int, array{itemId: int|string, quantity: int}>}  $data
     */
    public function create(array $data, int $branchId, int $employeeId): Shipment;

    /**
     * Walk the ladder of spec §4.2 — `pending → in_transit → delivered`, with
     * `cancelled` reachable from the first two — and apply that rung's side effects:
     * the stock movements, the timestamps and the shipping-fee expense.
     *
     * All of it inside one transaction, taking locks in the canonical order
     * stock → shipment → treasury.
     *
     * @throws ModelNotFoundException 404, unknown shipment
     */
    public function updateStatus(int $id, string $newStatus, int $branchId, int $employeeId): Shipment;
}
