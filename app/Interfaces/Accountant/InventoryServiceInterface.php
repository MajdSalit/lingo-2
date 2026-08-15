<?php

namespace App\Interfaces\Accountant;

use App\Models\InventoryAdjustment;
use App\Models\InventorySupplyRequest;
use App\Models\StudentDeliverable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Everything the accountant does to stock that is not a shipment.
 *
 * The whole surface is declared here in Task 3 even though Tasks 4, 6 and 7 fill most of
 * the bodies. The decorators in Task 8 are written once against this interface; a method
 * added to it afterwards is a method the Cached and Logged layers silently do not cover,
 * and a missing bump on a write is exactly the class of bug that ships stale stock
 * figures to a second branch. Bodies may move. These signatures may not.
 *
 * Branch handling is EXPLICIT throughout (spec §2.2): none of the inventory models use
 * BelongsToBranch, because logistics is cross-branch by nature — a warehouse approver
 * actions a request raised by Damascus, and a shipment has two branches. Every method
 * therefore takes the caller's `$branchId` and decides for itself what that permits:
 * reads accept any branch, writes require the caller to own the side of the transfer the
 * operation belongs to.
 */
interface InventoryServiceInterface
{
    // ---- Task 3: reads -------------------------------------------------------------

    /**
     * The main warehouse's shelf, with the four stats the contract's header cards show.
     *
     * Takes no branch: the warehouse is resolved from `branches.is_main_warehouse`, which
     * only the seeder can set. Reads are open to every branch, so there is nothing to
     * authorise here.
     *
     * @return array{stats: array<string, int>, items: Collection}
     */
    public function mainStock(): array;

    /**
     * One branch's shelf and its stats. Any authenticated accountant may read any
     * branch — cross-branch visibility is the feature, not an oversight.
     *
     * @return array{stats: array<string, int>, items: Collection}
     *
     * @throws ModelNotFoundException 404, unknown branch
     */
    public function branchStock(int $branchId): array;

    // ---- Task 4: supply requests ---------------------------------------------------

    /**
     * Raise a request for stock. `$branchId` is the caller's branch and must equal the
     * body's `targetBranchId` — you request stock for yourself.
     *
     * @param  array{itemId?: int|string, itemTitle?: string, targetBranchId?: int, sourceBranchId?: int, requestedQty?: int, reason?: string|null}  $data
     */
    public function createRequest(array $data, int $branchId, int $employeeId): InventorySupplyRequest;

    /**
     * Edit a request the caller's branch raised. 409 unless it is still pending.
     *
     * @param  array{itemId?: int|string, itemTitle?: string, requestedQty?: int, reason?: string|null}  $data
     */
    public function updateRequest(int $id, array $data, int $branchId): InventorySupplyRequest;

    /**
     * Withdraw a request the caller's branch raised: status becomes cancelled and the row
     * is soft-deleted. Returns the cancelled row so the controller can echo it back.
     */
    public function cancelRequest(int $id, int $branchId): InventorySupplyRequest;

    /**
     * Approve or reject a request aimed at the caller's branch — the fulfiller decides.
     * Approval also creates the pending shipment, in the same transaction.
     *
     * @param  array{action?: string, approvedQty?: int|null, rejectionReason?: string|null}  $data
     */
    public function actionRequest(int $id, array $data, int $branchId, int $employeeId): InventorySupplyRequest;

    // ---- Task 6: adjustments & reconciliation --------------------------------------

    /**
     * A hand-written stock movement: damage, loss or correction. The machine-generated
     * types (shipment_out, student_claim, …) are not client-settable.
     *
     * @param  array{itemId?: int|string, branchId?: int, type?: string, quantityChange?: int, reason?: string|null}  $data
     */
    public function adjust(array $data, int $branchId, int $employeeId): InventoryAdjustment;

    /**
     * Open physical counts at a branch — those with no `applied_at` — as discrepancies
     * against the system figure.
     */
    public function reconciliation(int $branchId): Collection;

    /**
     * Record a shelf count and, unless `apply` is false, move stock to match it.
     *
     * @param  array{branchId?: int, apply?: bool, items?: array<int, array{itemId: int|string, countedQty: int}>}  $data
     * @return int how many items were actually adjusted
     */
    public function applyReconciliation(array $data, int $branchId, int $employeeId): int;

    // ---- Task 7: student deliverables ----------------------------------------------

    /**
     * Hand an item to a student, gated on their arrears (spec §2.9).
     *
     * @param  array{itemId?: int|string, branchId?: int, quantity?: int, dueBackAt?: string|null}  $data
     */
    public function claimDeliverable(int $studentId, array $data, int $branchId, int $employeeId): StudentDeliverable;
}
