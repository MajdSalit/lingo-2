<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\InventoryAdjustmentType;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\InventoryAdjustment;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Shipment;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\InventoryMovementService;
use App\Services\Accountant\ShipmentService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The shipment ladder and everything that hangs off it.
 *
 * Every refusal is asserted twice — the exception AND the database being untouched. Phase
 * 1 shipped an endpoint that answered 201 to a foreign branch and permanently burned a
 * drawer's one closure slot; a test that had checked only the status code would have
 * passed against it.
 *
 * The ledger chain is asserted on every path that moves stock: the newest adjustment for
 * an item at a branch must carry the `quantity_after` that `inventory_stocks.quantity`
 * now holds. That is the invariant of spec §2.3, and it is what makes the running total
 * replayable rather than merely plausible.
 */
class ShipmentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $warehouse;

    private Branch $damascus;

    private Branch $homs;

    private Employee $warehouseStaff;

    private Employee $damascusStaff;

    private InventoryItem $book;

    private InventoryItem $pens;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Branch::factory()->create(['name' => 'Main warehouse', 'is_main_warehouse' => true]);
        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->homs = Branch::factory()->create(['name' => 'Homs']);

        $this->warehouseStaff = Employee::factory()->create(['branch_id' => $this->warehouse->id]);
        $this->damascusStaff = Employee::factory()->create(['branch_id' => $this->damascus->id]);

        $this->book = $this->item('MN-BK-101', 'Headway Elementary', 12);
        $this->pens = $this->item('MN-ST-102', 'Pen box', 2);

        $this->stock($this->book, $this->warehouse, 100);
        $this->stock($this->pens, $this->warehouse, 50);
        // Damascus already holds the book and has never held a pen box — the delivery
        // has to create that second row from nothing.
        $this->stock($this->book, $this->damascus, 5);

        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->warehouse->id, 'employee_id' => $this->warehouseStaff->id,
            'name' => 'Warehouse drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
    }

    private function service(): ShipmentService
    {
        return new ShipmentService(
            new InventoryMovementService,
            new TreasuryService(new ExchangeRateService),
        );
    }

    private function item(string $code, string $title, float $cost): InventoryItem
    {
        return InventoryItem::create([
            'code' => $code, 'title' => $title, 'category' => 'كتب دراسية',
            'unit_cost_usd' => $cost, 'unit_price_usd' => $cost * 2,
        ]);
    }

    private function stock(InventoryItem $item, Branch $branch, int $quantity): InventoryStock
    {
        return InventoryStock::create([
            'inventory_item_id' => $item->id, 'branch_id' => $branch->id,
            'quantity' => $quantity, 'min_quantity' => 0,
        ]);
    }

    private function quantity(InventoryItem $item, Branch $branch): ?int
    {
        $row = InventoryStock::where('inventory_item_id', $item->id)
            ->where('branch_id', $branch->id)
            ->first();

        return $row?->quantity;
    }

    /** The ordinary shipment: two lines out of the warehouse, bound for Damascus. */
    private function pendingShipment(array $overrides = []): Shipment
    {
        return $this->service()->create(array_merge([
            'targetBranchId' => $this->damascus->id,
            'items' => [
                ['itemId' => $this->book->id, 'quantity' => 10],
                ['itemId' => $this->pens->code, 'quantity' => 4],
            ],
        ], $overrides), $this->warehouse->id, $this->warehouseStaff->id);
    }

    /**
     * Spec §2.3's invariant, asserted rather than assumed: the newest ledger row for this
     * item at this branch says exactly what the stock row now holds.
     */
    private function assertLedgerAgreesWithStock(InventoryItem $item, Branch $branch): void
    {
        $newest = InventoryAdjustment::where('inventory_item_id', $item->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($newest, "no ledger row for {$item->code} at {$branch->name}");
        $this->assertSame(
            $this->quantity($item, $branch),
            (int) $newest->quantity_after,
            "the ledger and the stock row disagree for {$item->code} at {$branch->name}"
        );
    }

    // ---- create ------------------------------------------------------------------------

    public function test_a_new_shipment_derives_its_type_recomputes_its_value_and_moves_nothing(): void
    {
        $shipment = $this->pendingShipment(['shippingFeeUSD' => 25]);

        $this->assertSame('SHP-'.$shipment->id, $shipment->code);
        $this->assertSame(ShipmentStatus::PENDING, $shipment->status);
        // Out of the flagged warehouse, so main_to_branch — derived from the branches,
        // never taken from the body.
        $this->assertSame(ShipmentTransferType::MAIN_TO_BRANCH, $shipment->transfer_type);
        // 10 * 12 + 4 * 2, recomputed from the lines.
        $this->assertSame(128.0, (float) $shipment->items_value_usd);
        // The accessor, not a third stored column: 128 + 25.
        $this->assertSame(153.0, $shipment->total_amount_usd);
        $this->assertCount(2, $shipment->items);
        // The catalogue cost is frozen on the line, so a later price change cannot
        // restate what this shipment was worth when it moved.
        $this->assertSame(12.0, (float) $shipment->items->firstWhere('inventory_item_id', $this->book->id)->unit_cost_usd);

        // Nothing has left the shelf: dispatch is a separate decision.
        $this->assertSame(100, $this->quantity($this->book, $this->warehouse));
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertNull($shipment->dispatched_at);
    }

    public function test_a_branch_to_branch_move_and_a_move_back_to_the_warehouse_are_typed_correctly(): void
    {
        $toWarehouse = $this->service()->create([
            'targetBranchId' => $this->warehouse->id,
            'items' => [['itemId' => $this->book->id, 'quantity' => 1]],
        ], $this->damascus->id, $this->damascusStaff->id);

        $betweenBranches = $this->service()->create([
            'targetBranchId' => $this->homs->id,
            'items' => [['itemId' => $this->book->id, 'quantity' => 1]],
        ], $this->damascus->id, $this->damascusStaff->id);

        $this->assertSame(ShipmentTransferType::BRANCH_TO_MAIN, $toWarehouse->transfer_type);
        $this->assertSame(ShipmentTransferType::BRANCH_TO_BRANCH, $betweenBranches->transfer_type);
    }

    public function test_a_shipment_raised_out_of_another_branch_is_refused_and_nothing_is_written(): void
    {
        try {
            $this->service()->create([
                'sourceBranchId' => $this->warehouse->id,
                'targetBranchId' => $this->homs->id,
                'items' => [['itemId' => $this->book->id, 'quantity' => 1]],
            ], $this->damascus->id, $this->damascusStaff->id);

            $this->fail('a shipment out of a foreign branch was accepted');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseCount('shipment_items', 0);
    }

    public function test_a_shipment_to_the_callers_own_branch_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        try {
            $this->service()->create([
                'targetBranchId' => $this->warehouse->id,
                'items' => [['itemId' => $this->book->id, 'quantity' => 1]],
            ], $this->warehouse->id, $this->warehouseStaff->id);
        } finally {
            // A self-transfer would decrement and increment the same shelf and leave two
            // adjustments explaining a movement that never happened.
            $this->assertDatabaseCount('shipments', 0);
        }
    }

    public function test_the_same_item_on_two_lines_is_refused_rather_than_breaking_the_unique_index(): void
    {
        $this->expectException(ValidationException::class);

        try {
            $this->service()->create([
                'targetBranchId' => $this->damascus->id,
                'items' => [
                    ['itemId' => $this->book->id, 'quantity' => 3],
                    ['itemId' => 'MN-BK-101', 'quantity' => 4],
                ],
            ], $this->warehouse->id, $this->warehouseStaff->id);
        } finally {
            $this->assertDatabaseCount('shipments', 0);
        }
    }

    public function test_an_item_that_matches_nothing_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        try {
            $this->service()->create([
                'targetBranchId' => $this->damascus->id,
                'items' => [['itemId' => 'MN-XX-999', 'quantity' => 1]],
            ], $this->warehouse->id, $this->warehouseStaff->id);
        } finally {
            $this->assertDatabaseCount('shipments', 0);
        }
    }

    // ---- the ladder --------------------------------------------------------------------

    public function test_the_full_ladder_takes_stock_off_the_source_and_puts_it_on_the_target(): void
    {
        $shipment = $this->pendingShipment();

        $dispatched = $this->service()->updateStatus(
            $shipment->id, ShipmentStatus::IN_TRANSIT->value, $this->warehouse->id, $this->warehouseStaff->id
        );

        $this->assertSame(ShipmentStatus::IN_TRANSIT, $dispatched->status);
        $this->assertNotNull($dispatched->dispatched_at);
        $this->assertSame(90, $this->quantity($this->book, $this->warehouse));
        $this->assertSame(46, $this->quantity($this->pens, $this->warehouse));
        // Nothing arrives until it is received: the pen box row at Damascus does not
        // exist yet, and the book's is untouched.
        $this->assertSame(5, $this->quantity($this->book, $this->damascus));
        $this->assertNull($this->quantity($this->pens, $this->damascus));

        $delivered = $this->service()->updateStatus(
            $shipment->id, ShipmentStatus::DELIVERED->value, $this->damascus->id, $this->damascusStaff->id
        );

        $this->assertSame(ShipmentStatus::DELIVERED, $delivered->status);
        $this->assertNotNull($delivered->delivered_at);
        $this->assertSame(15, $this->quantity($this->book, $this->damascus));
        // firstOrCreate at 0 then +4: a branch receiving an item for the first time.
        $this->assertSame(4, $this->quantity($this->pens, $this->damascus));

        $ledger = InventoryAdjustment::orderBy('id')->get();
        $this->assertCount(4, $ledger);
        $this->assertSame(
            [InventoryAdjustmentType::SHIPMENT_OUT, InventoryAdjustmentType::SHIPMENT_OUT,
                InventoryAdjustmentType::SHIPMENT_IN, InventoryAdjustmentType::SHIPMENT_IN],
            $ledger->pluck('type')->all()
        );
        // Every row names the shipment that caused it, so a discrepancy is attributable.
        $this->assertSame([$shipment->id], $ledger->pluck('shipment_id')->unique()->values()->all());

        $this->assertLedgerAgreesWithStock($this->book, $this->warehouse);
        $this->assertLedgerAgreesWithStock($this->pens, $this->warehouse);
        $this->assertLedgerAgreesWithStock($this->book, $this->damascus);
        $this->assertLedgerAgreesWithStock($this->pens, $this->damascus);
    }

    public function test_a_dispatch_locks_its_lines_in_ascending_item_order(): void
    {
        // The lines are written high id first on purpose. applyMany() owns the total lock
        // order (spec §2.4) and every caller must inherit it; a shipment that locked in
        // body order would be the second total order that deadlocks against the first.
        $shipment = $this->service()->create([
            'targetBranchId' => $this->damascus->id,
            'items' => [
                ['itemId' => $this->pens->id, 'quantity' => 2],
                ['itemId' => $this->book->id, 'quantity' => 2],
            ],
        ], $this->warehouse->id, $this->warehouseStaff->id);

        $this->service()->updateStatus(
            $shipment->id, ShipmentStatus::IN_TRANSIT->value, $this->warehouse->id, $this->warehouseStaff->id
        );

        $this->assertSame(
            [$this->book->id, $this->pens->id],
            InventoryAdjustment::orderBy('id')->pluck('inventory_item_id')->all()
        );
    }

    public function test_a_backwards_transition_is_a_four_hundred_and_changes_nothing(): void
    {
        $shipment = $this->pendingShipment();
        $this->service()->updateStatus(
            $shipment->id, ShipmentStatus::IN_TRANSIT->value, $this->warehouse->id, $this->warehouseStaff->id
        );

        try {
            $this->service()->updateStatus(
                $shipment->id, ShipmentStatus::PENDING->value, $this->warehouse->id, $this->warehouseStaff->id
            );

            $this->fail('a shipment walked back down the ladder');
        } catch (AccountantApiException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }

        $this->assertSame(ShipmentStatus::IN_TRANSIT, $shipment->fresh()->status);
        // The dispatch's two rows, and not one more: the refused move wrote nothing.
        $this->assertDatabaseCount('inventory_adjustments', 2);
        $this->assertSame(90, $this->quantity($this->book, $this->warehouse));
    }

    public function test_a_skipped_rung_is_refused_so_stock_cannot_appear_from_nowhere(): void
    {
        $shipment = $this->pendingShipment();

        try {
            $this->service()->updateStatus(
                $shipment->id, ShipmentStatus::DELIVERED->value, $this->damascus->id, $this->damascusStaff->id
            );

            $this->fail('a pending shipment was delivered without ever being dispatched');
        } catch (AccountantApiException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }

        // The one way this subsystem could invent stock: units on the target shelf that
        // were never taken off the source's.
        $this->assertSame(5, $this->quantity($this->book, $this->damascus));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_delivered_is_terminal(): void
    {
        $shipment = $this->pendingShipment();
        $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);
        $this->service()->updateStatus($shipment->id, ShipmentStatus::DELIVERED->value,
            $this->damascus->id, $this->damascusStaff->id);

        try {
            $this->service()->updateStatus($shipment->id, ShipmentStatus::CANCELLED->value,
                $this->damascus->id, $this->damascusStaff->id);

            $this->fail('a delivered shipment was cancelled');
        } catch (AccountantApiException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }

        $this->assertSame(ShipmentStatus::DELIVERED, $shipment->fresh()->status);
        $this->assertDatabaseCount('inventory_adjustments', 4);
        $this->assertSame(15, $this->quantity($this->book, $this->damascus));
    }

    public function test_cancelling_in_transit_returns_the_stock_to_the_source(): void
    {
        $shipment = $this->pendingShipment();
        $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);

        $cancelled = $this->service()->updateStatus($shipment->id, ShipmentStatus::CANCELLED->value,
            $this->damascus->id, $this->damascusStaff->id);

        $this->assertSame(ShipmentStatus::CANCELLED, $cancelled->status);
        // The units are real. They are not lost because the paperwork was withdrawn.
        $this->assertSame(100, $this->quantity($this->book, $this->warehouse));
        $this->assertSame(50, $this->quantity($this->pens, $this->warehouse));
        // Nothing arrived at the target, so nothing is taken back from it either.
        $this->assertSame(5, $this->quantity($this->book, $this->damascus));

        $returns = InventoryAdjustment::where('type', InventoryAdjustmentType::CORRECTION->value)->get();
        $this->assertCount(2, $returns);
        $this->assertLedgerAgreesWithStock($this->book, $this->warehouse);
        $this->assertLedgerAgreesWithStock($this->pens, $this->warehouse);
    }

    public function test_cancelling_while_pending_moves_nothing(): void
    {
        $shipment = $this->pendingShipment();

        $this->service()->updateStatus($shipment->id, ShipmentStatus::CANCELLED->value,
            $this->warehouse->id, $this->warehouseStaff->id);

        $this->assertSame(ShipmentStatus::CANCELLED, $shipment->fresh()->status);
        $this->assertSame(100, $this->quantity($this->book, $this->warehouse));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_a_dispatch_beyond_available_stock_writes_nothing(): void
    {
        $shipment = $this->service()->create([
            'targetBranchId' => $this->damascus->id,
            'items' => [
                ['itemId' => $this->book->id, 'quantity' => 10],
                ['itemId' => $this->pens->id, 'quantity' => 5000],
            ],
        ], $this->warehouse->id, $this->warehouseStaff->id);

        try {
            $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
                $this->warehouse->id, $this->warehouseStaff->id);

            $this->fail('a shipment left with stock the warehouse does not have');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        // The book line comes FIRST in lock order and would have been decremented before
        // the pen line failed. Both must be back.
        $this->assertSame(100, $this->quantity($this->book, $this->warehouse));
        $this->assertSame(50, $this->quantity($this->pens, $this->warehouse));
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(ShipmentStatus::PENDING, $shipment->fresh()->status);
        $this->assertNull($shipment->fresh()->dispatched_at);
    }

    // ---- branch rules ------------------------------------------------------------------

    public function test_a_branch_on_neither_side_cannot_walk_any_rung(): void
    {
        $shipment = $this->pendingShipment();
        $homsStaff = Employee::factory()->create(['branch_id' => $this->homs->id]);

        foreach ([ShipmentStatus::IN_TRANSIT, ShipmentStatus::DELIVERED, ShipmentStatus::CANCELLED] as $target) {
            try {
                $this->service()->updateStatus($shipment->id, $target->value, $this->homs->id, $homsStaff->id);

                $this->fail("a third branch moved a shipment to {$target->value}");
            } catch (AccountantApiException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        $this->assertSame(ShipmentStatus::PENDING, $shipment->fresh()->status);
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(100, $this->quantity($this->book, $this->warehouse));
    }

    public function test_only_the_source_dispatches_and_only_the_target_receives(): void
    {
        $shipment = $this->pendingShipment();

        try {
            // The target cannot dispatch what has not left the source's shelf.
            $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
                $this->damascus->id, $this->damascusStaff->id);

            $this->fail('the target branch dispatched a shipment');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertDatabaseCount('inventory_adjustments', 0);

        $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);

        try {
            // And the source cannot sign for a delivery it never received.
            $this->service()->updateStatus($shipment->id, ShipmentStatus::DELIVERED->value,
                $this->warehouse->id, $this->warehouseStaff->id);

            $this->fail('the source branch received its own shipment');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(ShipmentStatus::IN_TRANSIT, $shipment->fresh()->status);
        $this->assertDatabaseCount('inventory_adjustments', 2);
    }

    // ---- the shipping fee (spec §2.5) --------------------------------------------------

    public function test_a_fee_bearing_dispatch_books_exactly_one_expense_at_the_source(): void
    {
        $shipment = $this->pendingShipment(['shippingFeeUSD' => 50, 'carrier' => 'Al-Fardous']);

        $dispatched = $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);

        $logs = MainTreasuryLog::withoutGlobalScopes()->get();
        $this->assertCount(1, $logs);

        $log = $logs->first();
        $this->assertSame(TreasuryLogType::EXPENSE->value, $log->transaction_type->value);
        $this->assertSame(TreasuryCategory::SHIPPING->value, $log->category);
        // At the SOURCE branch: the branch that engaged the carrier is the one that pays.
        $this->assertSame($this->warehouse->id, $log->branch_id);
        $this->assertSame(50.0, (float) $log->paid_usd);
        // 50 USD at 15,000 — not 50, which is what a 1:1 fallback would have written.
        $this->assertSame(750000.0, (float) $log->amount);
        $this->assertSame('shipments', $log->source_type);
        $this->assertSame($shipment->id, (int) $log->source_id);

        // The shipment points back at the voucher, so the accountant can open it.
        $this->assertSame((int) $log->id, (int) $dispatched->treasury_log_id);
        $this->assertSame(-750000.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);

        // Delivery is not a second billable event.
        $this->service()->updateStatus($shipment->id, ShipmentStatus::DELIVERED->value,
            $this->damascus->id, $this->damascusStaff->id);
        $this->assertSame(1, MainTreasuryLog::withoutGlobalScopes()->count());
    }

    public function test_a_fee_free_dispatch_books_nothing(): void
    {
        $shipment = $this->pendingShipment();

        $dispatched = $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);

        $this->assertNull($dispatched->treasury_log_id);
        $this->assertSame(0, MainTreasuryLog::withoutGlobalScopes()->count());
    }

    public function test_a_fee_bearing_dispatch_with_no_exchange_rate_fails_and_leaves_the_shipment_pending(): void
    {
        // record() refuses USD without a rate rather than booking at 1:1 — a 15,000x
        // error that hides behind a self-consistent receipt. That guard is not weakened
        // for shipping, so the whole dispatch fails with it.
        ExchangeRate::query()->delete();

        $shipment = $this->pendingShipment(['shippingFeeUSD' => 50]);

        try {
            $this->service()->updateStatus($shipment->id, ShipmentStatus::IN_TRANSIT->value,
                $this->warehouse->id, $this->warehouseStaff->id);

            $this->fail('a fee-bearing shipment was dispatched with no exchange rate');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_usd', $e->errors());
        }

        $fresh = $shipment->fresh();
        $this->assertSame(ShipmentStatus::PENDING, $fresh->status);
        $this->assertNull($fresh->dispatched_at);
        $this->assertNull($fresh->treasury_log_id);
        // The stock movements ran BEFORE the treasury call — lock order — so this is the
        // assertion that proves they were rolled back with it.
        $this->assertSame(100, $this->quantity($this->book, $this->warehouse));
        $this->assertSame(50, $this->quantity($this->pens, $this->warehouse));
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertSame(0, MainTreasuryLog::withoutGlobalScopes()->count());
    }

    // ---- the board ---------------------------------------------------------------------

    public function test_the_board_is_newest_first_and_filters_by_status_and_by_either_side(): void
    {
        $toDamascus = $this->pendingShipment();
        $toHoms = $this->service()->create([
            'targetBranchId' => $this->homs->id,
            'items' => [['itemId' => $this->book->id, 'quantity' => 1]],
        ], $this->warehouse->id, $this->warehouseStaff->id);
        $this->service()->updateStatus($toHoms->id, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);

        $all = $this->service()->list([]);
        $this->assertSame([$toHoms->id, $toDamascus->id], collect($all->items())->pluck('id')->all());

        $inTransit = $this->service()->list(['status' => ShipmentStatus::IN_TRANSIT->value]);
        $this->assertSame([$toHoms->id], collect($inTransit->items())->pluck('id')->all());

        // A branch cares equally about what it sends and what is coming to it, so the
        // filter matches EITHER side.
        $damascusBoard = $this->service()->list(['branchId' => $this->damascus->id]);
        $this->assertSame([$toDamascus->id], collect($damascusBoard->items())->pluck('id')->all());

        $warehouseBoard = $this->service()->list(['branchId' => $this->warehouse->id]);
        $this->assertCount(2, $warehouseBoard->items());

        // Grouped orWhere: an ungrouped one would escape the status predicate and hand
        // back the pending shipment too.
        $narrowed = $this->service()->list([
            'status' => ShipmentStatus::IN_TRANSIT->value,
            'branchId' => $this->damascus->id,
        ]);
        $this->assertCount(0, $narrowed->items());
    }

    public function test_an_unknown_shipment_is_not_found(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $this->service()->updateStatus(999999, ShipmentStatus::IN_TRANSIT->value,
            $this->warehouse->id, $this->warehouseStaff->id);
    }
}
