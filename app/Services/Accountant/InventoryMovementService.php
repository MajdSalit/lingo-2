<?php

namespace App\Services\Accountant;

use App\Enums\InventoryAdjustmentType;
use App\Models\InventoryAdjustment;
use App\Models\InventoryStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The single primitive through which `inventory_stocks.quantity` is ever allowed to move.
 *
 * The invariant (spec §2.3, and the comment at the head of the stocks migration): the
 * quantity column is a cached running total, and nothing may write it without writing the
 * matching `inventory_adjustments` row in the same transaction, carrying before / change /
 * after. That is what makes the total replayable and every discrepancy attributable. Every
 * other Accountant service — shipments, adjustments, reconciliation, student claims — goes
 * through here rather than touching the column itself.
 *
 * Undecorated and without an interface, deliberately, the same treatment FileStorageService
 * gets. It is not an API surface, it is shared internals; an interface would invite a
 * Cached() layer around a write path, and both real callers already bump the one
 * `inventory_version` counter the subsystem uses. Laravel resolves the concrete class on
 * its own, so it needs no binding in AppServiceProvider either.
 */
class InventoryMovementService
{
    public function __construct(
        // Defaulted to the class the container injects anyway, so the hand-built
        // instances in the unit tests keep working unchanged; a class-typed parameter is
        // still resolved through make() when the container builds this service.
        private readonly StaffNotifier $notifier = new StaffNotifier,
    ) {}

    /**
     * Move `$delta` units of one item at one branch, and write the ledger row that
     * explains the move.
     *
     * @param  int  $delta  signed: negative takes stock out, positive puts it in
     * @param  array{reason?: string|null, shipment_id?: int|null, student_id?: int|null}  $context
     *
     * @throws LogicException when called outside a transaction
     * @throws ValidationException 422, when the movement would drive stock below zero
     */
    public function apply(
        int $itemId,
        int $branchId,
        int $delta,
        InventoryAdjustmentType $type,
        int $employeeId,
        array $context = []
    ): InventoryAdjustment {
        // Not defensive programming — it is the reason this class exists. A movement that
        // commits on its own is worse than one that never happened: stock and ledger agree
        // with each other, while the shipment, claim or reconciliation they belong to has
        // been rolled back, so the numbers reconcile and the reason for them is simply
        // gone. The caller owns the transaction because the caller is the one with the
        // other writes that have to land or fail alongside this one.
        if (DB::transactionLevel() === 0) {
            throw new LogicException(
                'InventoryMovementService::apply() must be called inside a DB::transaction(). '
                .'Stock may only move together with the shipment, claim or count that caused it.'
            );
        }

        // firstOrCreate, not findOrFail: a branch receiving an item for the very first time
        // has no stock row at all, and the delivery is what brings it into existence at 0.
        // lockForUpdate() carries into the SELECT firstOrCreate runs, so an existing row is
        // held for the rest of the caller's transaction and two accountants cannot both
        // claim the last copy of a book. Two transactions that BOTH miss race to insert
        // instead — unique(inventory_item_id, branch_id) is what stops the duplicate there,
        // and the loser fails its insert and rolls the whole caller back, which is right.
        $stock = InventoryStock::lockForUpdate()->firstOrCreate(
            ['inventory_item_id' => $itemId, 'branch_id' => $branchId],
            ['quantity' => 0, 'min_quantity' => 0]
        );

        $before = (int) $stock->quantity;
        $after = $before + $delta;

        // The column is signed so a bug that gets past this guard is *visible* to
        // reconciliation rather than wrapping — but nothing is allowed past it on purpose.
        if ($after < 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Insufficient stock for "'.($stock->item?->title ?? 'item #'.$itemId).'" at this branch: '
                    .$before.' available, '.abs($delta).' requested.',
            ]);
        }

        // Ledger first, running total second. Both land or neither does, so the order is
        // not load-bearing for correctness — but writing the explanation before the number
        // it explains is the habit that keeps a future early-return from leaving a moved
        // quantity with nothing behind it.
        $adjustment = InventoryAdjustment::create([
            'inventory_item_id' => $itemId,
            'branch_id' => $branchId,
            'type' => $type,
            'quantity_change' => $delta,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'reason' => $context['reason'] ?? null,
            'shipment_id' => $context['shipment_id'] ?? null,
            'student_id' => $context['student_id'] ?? null,
            'performed_by' => $employeeId,
        ]);

        $stock->quantity = $after;
        $stock->save();

        $this->notifyIfStockCrossedItsMinimum($stock, $before, $after);

        return $adjustment;
    }

    /**
     * The staff feed's `low_stock` line (spec §2.4) — fired on the CROSSING, not on the
     * state.
     *
     * `$before` above the minimum and `$after` at or below it, both halves required. The
     * tempting condition is `$after <= $min` on its own, and it is wrong: a shelf that is
     * already low is moved by every claim and every damage write-off, so that version
     * emits one notification per movement and buries the feed under the very item the
     * accountant has already been told about. The edge happens once and is once worth
     * saying.
     *
     * Deferred to the commit for the same reason the cache bumps are: apply() runs inside
     * the caller's transaction, and a claim that rolls back at the next statement must not
     * leave a notification about a shelf that never moved. afterCommit() drops the
     * callback on rollback, which is exactly that. StaffNotifier swallows its own
     * failures, which it has to — this closure runs from Connection::commit(), where a
     * throw would turn an already-committed movement into a 500.
     */
    private function notifyIfStockCrossedItsMinimum(InventoryStock $stock, int $before, int $after): void
    {
        $minimum = (int) $stock->min_quantity;

        if ($before > $minimum && $after <= $minimum) {
            DB::afterCommit(fn () => $this->notifier->lowStock($stock));
        }
    }

    /**
     * The live quantity of each row a batch is about to move, read under lock.
     *
     * Reconciliation is the one caller that cannot state its deltas up front: it is handed
     * a counted quantity and owes the difference against whatever is really on the shelf
     * *at the moment it settles*, not against the figure the counter wrote down in the
     * field. Deriving that difference from an unlocked read is the subtle version of the
     * bug this class exists to prevent — apply() takes its own locking read, which under
     * REPEATABLE READ sees the latest committed row rather than the caller's snapshot, so
     * the ledger would stay self-consistent while the resulting quantity quietly missed the
     * count by whatever moved in between.
     *
     * It lives here rather than in the caller because of the total lock order (spec §2.4):
     * these are the very rows applyMany() is about to take, so taking them anywhere else
     * would be a second writer with a second order — the inversion the rule exists to
     * prevent. One statement, ordered by the same key applyMany() sorts on.
     *
     * A branch that has never held an item has no row to lock and is simply absent from
     * the result; the caller reads that as 0 and apply() creates the row at 0.
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, int> inventory_item_id => quantity
     *
     * @throws LogicException when called outside a transaction
     */
    public function lockedQuantities(int $branchId, array $itemIds): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException(
                'InventoryMovementService::lockedQuantities() must be called inside a DB::transaction(). '
                .'A lock taken outside one is released before the movement it was taken for.'
            );
        }

        if ($itemIds === []) {
            return [];
        }

        return InventoryStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('inventory_item_id', $itemIds)
            ->orderBy('inventory_item_id')
            ->lockForUpdate()
            ->pluck('quantity', 'inventory_item_id')
            ->map(fn ($quantity) => (int) $quantity)
            ->all();
    }

    /**
     * Apply a batch of movements in one deterministic lock order.
     *
     * Movements against the same item and branch chain correctly: each apply() re-reads the
     * row inside the transaction, so the second one starts from the first one's
     * `quantity_after`.
     *
     * @param  array<int, array{inventory_item_id: int, branch_id: int, delta: int, type: InventoryAdjustmentType, context?: array}>  $movements
     * @return array<int, InventoryAdjustment> in lock order, which is not necessarily input order
     */
    public function applyMany(array $movements, int $employeeId): array
    {
        // ---- CANONICAL LOCK ORDER: stock -> shipment -> treasury -------------------
        // and within stock, ascending item id. Phase 1 shipped two deadlocks by inverting
        // an order, one of them confirmed with a real ERROR 1205 lock wait timeout. Two
        // concurrent multi-line shipments touching the same pair of items must take those
        // two rows the same way round, or InnoDB breaks the cycle by killing one of them
        // in the middle of a stock movement.
        //
        // The spec words the rule as ascending `inventory_stocks.id`. The sort key here is
        // `inventory_item_id` because a first-ever movement at a branch has no stock row
        // yet and therefore no id to sort by — item id is the only key every movement is
        // guaranteed to have. It buys the same thing: one total order that every writer
        // agrees on, as long as every writer comes through here. branch_id breaks ties so
        // that a batch spanning two branches is ordered too, rather than left to whatever
        // order the caller happened to build its array in.
        usort($movements, fn (array $a, array $b) => [$a['inventory_item_id'], $a['branch_id']]
            <=> [$b['inventory_item_id'], $b['branch_id']]);

        // No transaction guard of its own: the first apply() below fires it, before any
        // row has been locked or written.
        return array_map(fn (array $movement) => $this->apply(
            $movement['inventory_item_id'],
            $movement['branch_id'],
            $movement['delta'],
            $movement['type'],
            $employeeId,
            $movement['context'] ?? []
        ), $movements);
    }
}
