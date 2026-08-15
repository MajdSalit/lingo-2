<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\InventoryAdjustmentType;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\InventoryAdjustment;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\Shipment;
use App\Models\Student;
use App\Services\Accountant\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/**
 * The stock-movement primitive. Everything asserted here is an invariant the rest of the
 * subsystem is allowed to assume: stock never moves without a ledger row that explains it,
 * never below zero, never outside its caller's transaction, and never in an order two
 * concurrent callers could take the other way round.
 */
class InventoryMovementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private InventoryItem $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        $this->book = $this->item('MN-BK-101', 'Headway Elementary');
    }

    private function service(): InventoryMovementService
    {
        return new InventoryMovementService;
    }

    private function item(string $code, string $title): InventoryItem
    {
        return InventoryItem::create([
            'code' => $code,
            'title' => $title,
            'category' => 'كتب دراسية',
            'unit_cost_usd' => 6.5,
            'unit_price_usd' => 9,
        ]);
    }

    private function stock(InventoryItem $item, int $quantity, ?Branch $branch = null): InventoryStock
    {
        return InventoryStock::create([
            'inventory_item_id' => $item->id,
            'branch_id' => ($branch ?? $this->branch)->id,
            'quantity' => $quantity,
            'min_quantity' => 0,
        ]);
    }

    public function test_a_positive_and_a_negative_movement_both_leave_the_ledger_agreeing_with_the_stock(): void
    {
        $stock = $this->stock($this->book, 10);

        DB::transaction(function () {
            $this->service()->apply($this->book->id, $this->branch->id, 15,
                InventoryAdjustmentType::CORRECTION, $this->employee->id, ['reason' => 'Delivery from supplier']);

            $this->service()->apply($this->book->id, $this->branch->id, -4,
                InventoryAdjustmentType::DAMAGE, $this->employee->id, ['reason' => 'Water damage']);
        });

        $ledger = InventoryAdjustment::orderBy('id')->get();

        $this->assertCount(2, $ledger);
        $this->assertSame([10, 15, 25], [$ledger[0]->quantity_before, $ledger[0]->quantity_change, $ledger[0]->quantity_after]);
        $this->assertSame([25, -4, 21], [$ledger[1]->quantity_before, $ledger[1]->quantity_change, $ledger[1]->quantity_after]);
        $this->assertSame('Water damage', $ledger[1]->reason);

        // The point of the whole class: the newest ledger row's quantity_after IS the
        // stock row. If these two ever disagree the running total has stopped being
        // replayable, and no later read can tell which of them is wrong.
        $this->assertSame(21, $stock->fresh()->quantity);
        $this->assertSame(21, $ledger->last()->quantity_after);
    }

    public function test_a_movement_below_zero_is_rejected_and_writes_nothing(): void
    {
        $stock = $this->stock($this->book, 3);

        try {
            DB::transaction(fn () => $this->service()->apply($this->book->id, $this->branch->id, -4,
                InventoryAdjustmentType::LOSS, $this->employee->id));
            $this->fail('a movement driving stock below zero must be rejected');
        } catch (ValidationException $e) {
            // The accountant has to be able to act on this without opening the stock page.
            $this->assertStringContainsString('Headway Elementary', $e->getMessage());
            $this->assertStringContainsString('3 available', $e->getMessage());
        }

        // Both tables, not just the exception. A rejection that still wrote its ledger row
        // would leave a movement on record that never happened.
        $this->assertSame(3, $stock->fresh()->quantity);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_apply_refuses_to_run_outside_a_transaction(): void
    {
        // RefreshDatabase wraps every test in a transaction, so transactionLevel() is
        // already 1 here and the guard could never be observed from a test at all. Drop to
        // 0 for the assertion and restore the level teardown expects to roll back. Nothing
        // written in setUp is needed below — the guard fires before the first query.
        DB::rollBack();

        try {
            $this->service()->apply(1, 1, 5, InventoryAdjustmentType::CORRECTION, 1);
            $this->fail('apply() must refuse to move stock outside a transaction');
        } catch (LogicException $e) {
            $this->assertStringContainsString('DB::transaction', $e->getMessage());
        } finally {
            DB::beginTransaction();
        }

        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_apply_many_locks_stock_rows_in_ascending_item_order(): void
    {
        $pens = $this->item('MN-ST-201', 'Pens');
        $bags = $this->item('MN-ST-202', 'Bags');

        foreach ([$this->book, $pens, $bags] as $item) {
            $this->stock($item, 50);
        }

        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            // The firstOrCreate SELECT is the lock. Its first binding is the item id, so
            // the bindings in arrival order ARE the lock order.
            if (preg_match('/^select .* from [`"]inventory_stocks[`"]/i', $query->sql)) {
                $locks[] = ['sql' => $query->sql, 'item' => (int) $query->bindings[0]];
            }
        });

        // Deliberately unsorted, and deliberately not the order the items were created in.
        $applied = DB::transaction(fn () => $this->service()->applyMany([
            ['inventory_item_id' => $bags->id, 'branch_id' => $this->branch->id, 'delta' => -1, 'type' => InventoryAdjustmentType::SHIPMENT_OUT],
            ['inventory_item_id' => $this->book->id, 'branch_id' => $this->branch->id, 'delta' => -2, 'type' => InventoryAdjustmentType::SHIPMENT_OUT],
            ['inventory_item_id' => $pens->id, 'branch_id' => $this->branch->id, 'delta' => -3, 'type' => InventoryAdjustmentType::SHIPMENT_OUT],
        ], $this->employee->id));

        $ascending = [$this->book->id, $pens->id, $bags->id];
        sort($ascending);

        // The ids are auto-increment, so "the created adjustments in id order" is the order
        // the rows were actually locked and written in.
        $this->assertSame($ascending, InventoryAdjustment::orderBy('id')->pluck('inventory_item_id')->all(),
            'applyMany() must lock and write in ascending item id — two concurrent multi-line '
            .'shipments taking the same pair of rows in opposite orders is a deadlock.');
        $this->assertSame($ascending, array_column($locks, 'item'));
        $this->assertSame($ascending, array_map(fn ($a) => $a->inventory_item_id, $applied));

        if (DB::connection()->getDriverName() !== 'mysql') {
            // lockForUpdate() compiles to nothing on SQLite, so there is no clause to look
            // for. Ordering above is still asserted on both drivers; only the lock itself
            // is unobservable here, and CI runs SQLite.
            return;
        }

        foreach ($locks as $lock) {
            $this->assertStringContainsString('for update', strtolower($lock['sql']),
                'the stock row was read without a row lock, so ordering the reads buys nothing.');
        }
    }

    public function test_a_first_ever_movement_at_a_branch_creates_the_stock_row_then_applies(): void
    {
        $newBranch = Branch::factory()->create();

        $adjustment = DB::transaction(fn () => $this->service()->apply(
            $this->book->id, $newBranch->id, 12,
            InventoryAdjustmentType::SHIPMENT_IN, $this->employee->id
        ));

        // A branch receiving an item for the first time has no stock row; the delivery is
        // what brings it into existence, at 0, before the movement lands on it.
        $this->assertSame(0, $adjustment->quantity_before);
        $this->assertSame(12, $adjustment->quantity_after);
        $this->assertDatabaseHas('inventory_stocks', [
            'inventory_item_id' => $this->book->id,
            'branch_id' => $newBranch->id,
            'quantity' => 12,
            'min_quantity' => 0,
        ]);
    }

    public function test_the_context_is_written_onto_the_ledger_row(): void
    {
        $this->stock($this->book, 5);
        $student = Student::factory()->create();
        $shipment = Shipment::create([
            'code' => 'SHP-8801',
            'source_branch_id' => $this->branch->id,
            'target_branch_id' => Branch::factory()->create()->id,
            'transfer_type' => ShipmentTransferType::BRANCH_TO_BRANCH,
            'status' => ShipmentStatus::PENDING,
            'created_by' => $this->employee->id,
        ]);

        $adjustment = DB::transaction(fn () => $this->service()->apply(
            $this->book->id, $this->branch->id, -1,
            InventoryAdjustmentType::STUDENT_CLAIM, $this->employee->id,
            ['reason' => 'Course pack', 'shipment_id' => $shipment->id, 'student_id' => $student->id]
        ));

        // These three keys are the contract Tasks 5, 6 and 7 pass through; a movement that
        // silently dropped them would leave a dispatch or a claim with no way back to the
        // ledger row it caused.
        $this->assertDatabaseHas('inventory_adjustments', [
            'id' => $adjustment->id,
            'reason' => 'Course pack',
            'shipment_id' => $shipment->id,
            'student_id' => $student->id,
            'performed_by' => $this->employee->id,
            'type' => InventoryAdjustmentType::STUDENT_CLAIM->value,
        ]);
    }
}
