<?php

namespace Tests\Feature\Accountant;

use App\Enums\InventoryAdjustmentType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryPhysicalCount;
use App\Models\InventoryStock;
use App\Models\User;
use Database\Seeders\InventoryItemSeeder;
use Database\Seeders\InventoryStockSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Endpoints 10-12: the hand-written adjustment, the open-discrepancy read, and the
 * reconciliation that settles a shelf count.
 *
 * Every refusal is asserted twice — once on the status code, once on the database being
 * untouched. Phase 1 shipped a treasury endpoint that answered 201 to a foreign branch's
 * id and permanently burned that drawer's one closure slot; a test that had checked only
 * the code would have passed against it.
 *
 * The fixture is the real seeder pair, so MN-BK-101 stands at 35 units in Damascus exactly
 * as it does on a fresh install.
 */
class InventoryAdjustmentEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $warehouse;

    private Branch $damascus;

    private Branch $homs;

    private User $user;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Branch::factory()->create(['name' => 'Main warehouse']);
        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->homs = Branch::factory()->create(['name' => 'Homs']);

        $this->seed([InventoryItemSeeder::class, InventoryStockSeeder::class]);
        $this->warehouse->refresh();

        $this->user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->damascus->id,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function itemId(string $code): int
    {
        return InventoryItem::where('code', $code)->value('id');
    }

    private function stockAt(int $branchId, string $code): int
    {
        return (int) InventoryStock::where('branch_id', $branchId)
            ->where('inventory_item_id', $this->itemId($code))
            ->value('quantity');
    }

    /** A count recorded but not settled, as the field would leave it. */
    private function openCount(int $branchId, string $code, int $systemQty, int $countedQty): InventoryPhysicalCount
    {
        return InventoryPhysicalCount::create([
            'branch_id' => $branchId,
            'inventory_item_id' => $this->itemId($code),
            'system_qty' => $systemQty,
            'counted_qty' => $countedQty,
            'counted_by' => $this->employee->id,
        ]);
    }

    // ---- endpoint 10: adjustments -------------------------------------------------------

    public function test_a_damage_write_off_moves_the_shelf_and_leaves_one_ledger_row(): void
    {
        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => 'MN-BK-101',
            'branchId' => $this->damascus->id,
            'type' => InventoryAdjustmentType::DAMAGE->value,
            'quantityChange' => -5,
            'reason' => 'تلف بفعل تسرب مياه',
        ])
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            // The contract's newStockLevel: what the shelf holds after the movement.
            ->assertJsonPath('data.new_stock_level', 30)
            ->assertJsonPath('data.quantity_before', 35)
            ->assertJsonPath('data.type', 'damage')
            ->assertJsonPath('data.item_code', 'MN-BK-101');

        $this->assertSame(30, $this->stockAt($this->damascus->id, 'MN-BK-101'));

        // Exactly one ledger row, and it agrees with the stock row it moved (spec §2.3).
        $this->assertDatabaseCount('inventory_adjustments', 1);
        $this->assertDatabaseHas('inventory_adjustments', [
            'inventory_item_id' => $this->itemId('MN-BK-101'),
            'branch_id' => $this->damascus->id,
            'type' => InventoryAdjustmentType::DAMAGE->value,
            'quantity_change' => -5,
            'quantity_before' => 35,
            'quantity_after' => 30,
            'reason' => 'تلف بفعل تسرب مياه',
            'performed_by' => $this->employee->id,
        ]);
    }

    public function test_a_correction_may_put_stock_back_and_may_name_the_item_by_id(): void
    {
        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => $this->itemId('MN-ST-103'),
            'branchId' => $this->damascus->id,
            'type' => InventoryAdjustmentType::CORRECTION->value,
            'quantityChange' => 7,
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.new_stock_level', 10);

        $this->assertSame(10, $this->stockAt($this->damascus->id, 'MN-ST-103'));
    }

    public function test_an_adjustment_past_zero_is_refused_and_writes_nothing(): void
    {
        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => 'MN-BK-101',
            'branchId' => $this->damascus->id,
            'type' => InventoryAdjustmentType::LOSS->value,
            'quantityChange' => -36,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(35, $this->stockAt($this->damascus->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_an_adjustment_of_nothing_is_refused(): void
    {
        // InventoryMovementService allows a zero delta because reconciliation genuinely
        // produces one, but a client asking to adjust a shelf by nothing has made a
        // mistake — answering 201 would leave a ledger row explaining a movement that
        // never happened.
        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => 'MN-BK-101',
            'branchId' => $this->damascus->id,
            'type' => InventoryAdjustmentType::CORRECTION->value,
            'quantityChange' => 0,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quantityChange');

        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_a_machine_generated_type_cannot_be_set_from_a_request_body(): void
    {
        // A caller able to send shipment_out could forge a movement that reads as a
        // dispatch no shipment ever made — the ledger would balance and its story would be
        // a lie. reconciliation is refused for the same reason: no count row behind it.
        foreach (['shipment_out', 'shipment_in', 'student_claim', 'reconciliation'] as $type) {
            $this->postJson('/api/accountant/inventory/adjustments', [
                'itemId' => 'MN-BK-101',
                'branchId' => $this->damascus->id,
                'type' => $type,
                'quantityChange' => -1,
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('type');
        }

        $this->assertSame(35, $this->stockAt($this->damascus->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_an_adjustment_at_another_branch_is_refused_and_writes_nothing(): void
    {
        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => 'MN-BK-101',
            'branchId' => $this->homs->id,
            'type' => InventoryAdjustmentType::DAMAGE->value,
            'quantityChange' => -5,
        ])
            ->assertStatus(403)
            ->assertJsonPath('status', false);

        $this->assertSame(35, $this->stockAt($this->homs->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    // ---- endpoints 11-12: reconciliation ------------------------------------------------

    public function test_a_count_recorded_without_applying_stays_open_and_is_listed(): void
    {
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'apply' => false,
            'items' => [
                ['itemId' => 'MN-BK-101', 'countedQty' => 30],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.adjusted_items_count', 0);

        // Recording a count moves nothing. That is the whole point of the flag.
        $this->assertSame(35, $this->stockAt($this->damascus->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertDatabaseHas('inventory_physical_counts', [
            'branch_id' => $this->damascus->id,
            'inventory_item_id' => $this->itemId('MN-BK-101'),
            'system_qty' => 35,
            'counted_qty' => 30,
            'applied_at' => null,
        ]);

        $this->getJson('/api/accountant/inventory/reconciliation')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.item_id', $this->itemId('MN-BK-101'))
            ->assertJsonPath('data.0.item_code', 'MN-BK-101')
            ->assertJsonPath('data.0.system_stock', 35)
            ->assertJsonPath('data.0.physical_stock', 30)
            // Negative: the shelf is short of what the system believes.
            ->assertJsonPath('data.0.discrepancy_qty', -5);
    }

    public function test_the_default_path_applies_the_count_and_empties_the_read(): void
    {
        // No `apply` key at all — the contract's body never sends one, and its success
        // example reports an item that was adjusted (spec §2.7).
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'items' => [
                ['itemId' => 'MN-BK-101', 'countedQty' => 30],
                // Already agrees with the system: recorded, settled, but not "adjusted".
                ['itemId' => 'MN-ST-101', 'countedQty' => 80],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.adjusted_items_count', 1);

        $this->assertSame(30, $this->stockAt($this->damascus->id, 'MN-BK-101'));
        $this->assertSame(80, $this->stockAt($this->damascus->id, 'MN-ST-101'));

        $this->assertDatabaseCount('inventory_adjustments', 1);
        $this->assertDatabaseHas('inventory_adjustments', [
            'inventory_item_id' => $this->itemId('MN-BK-101'),
            'branch_id' => $this->damascus->id,
            'type' => InventoryAdjustmentType::RECONCILIATION->value,
            'quantity_change' => -5,
            'quantity_before' => 35,
            'quantity_after' => 30,
            'performed_by' => $this->employee->id,
        ]);

        // Both counts are stamped, including the one that needed no movement — it was
        // still counted, and leaving it open would ask for it to be counted again.
        $this->assertSame(0, InventoryPhysicalCount::whereNull('applied_at')->count());
        $this->assertSame(2, InventoryPhysicalCount::whereNotNull('applied_at')
            ->where('applied_by', $this->employee->id)->count());

        $this->getJson('/api/accountant/inventory/reconciliation')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_applied_difference_is_computed_against_live_stock_not_the_snapshot(): void
    {
        // Monday: the counter finds 30 on a shelf the system says holds 35, and records it
        // without settling.
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'apply' => false,
            'items' => [['itemId' => 'MN-BK-101', 'countedQty' => 30]],
        ])->assertOk();

        // Tuesday: ten units are written off, so the shelf really holds 25.
        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => 'MN-BK-101',
            'branchId' => $this->damascus->id,
            'type' => InventoryAdjustmentType::DAMAGE->value,
            'quantityChange' => -10,
        ])->assertStatus(201);

        $this->assertSame(25, $this->stockAt($this->damascus->id, 'MN-BK-101'));

        // Wednesday: the count of 30 is settled. Against LIVE stock that is +5; against
        // Monday's snapshot of 35 it would be -5 and would land the shelf on 20 — a
        // quantity nobody has ever counted, written by the reconciliation that was
        // supposed to make the shelf true.
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'items' => [['itemId' => 'MN-BK-101', 'countedQty' => 30]],
        ])
            ->assertOk()
            ->assertJsonPath('data.adjusted_items_count', 1);

        // The counted quantity, exactly.
        $this->assertSame(30, $this->stockAt($this->damascus->id, 'MN-BK-101'));

        $this->assertDatabaseHas('inventory_adjustments', [
            'type' => InventoryAdjustmentType::RECONCILIATION->value,
            'quantity_change' => 5,
            'quantity_before' => 25,
            'quantity_after' => 30,
        ]);

        // One count row, upserted rather than duplicated, re-snapshotted to what was
        // really there when it was settled.
        $this->assertDatabaseCount('inventory_physical_counts', 1);
        $count = InventoryPhysicalCount::first();
        $this->assertSame(25, $count->system_qty);
        $this->assertSame(30, $count->counted_qty);
        $this->assertNotNull($count->applied_at);
    }

    public function test_counting_an_item_the_branch_has_never_stocked_opens_the_shelf_at_the_count(): void
    {
        InventoryStock::where('branch_id', $this->damascus->id)
            ->where('inventory_item_id', $this->itemId('MN-EQ-101'))
            ->delete();

        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'items' => [['itemId' => 'MN-EQ-101', 'countedQty' => 7]],
        ])
            ->assertOk()
            ->assertJsonPath('data.adjusted_items_count', 1);

        $this->assertSame(7, $this->stockAt($this->damascus->id, 'MN-EQ-101'));
        $this->assertDatabaseHas('inventory_adjustments', [
            'inventory_item_id' => $this->itemId('MN-EQ-101'),
            'quantity_before' => 0,
            'quantity_change' => 7,
            'quantity_after' => 7,
        ]);
    }

    public function test_a_reconciliation_for_another_branch_is_refused_and_writes_nothing(): void
    {
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->homs->id,
            'items' => [['itemId' => 'MN-BK-101', 'countedQty' => 1]],
        ])
            ->assertStatus(403)
            ->assertJsonPath('status', false);

        $this->assertSame(35, $this->stockAt($this->homs->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_physical_counts', 0);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_an_item_counted_twice_in_one_body_is_refused(): void
    {
        // Two counts of one shelf is a question only the caller can answer, and applying
        // both would chain their differences and land the quantity at neither figure.
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'items' => [
                ['itemId' => 'MN-BK-101', 'countedQty' => 30],
                ['itemId' => $this->itemId('MN-BK-101'), 'countedQty' => 31],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertSame(35, $this->stockAt($this->damascus->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_physical_counts', 0);
    }

    public function test_an_unknown_item_is_refused(): void
    {
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'items' => [['itemId' => 'NOT-A-CODE', 'countedQty' => 3]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('inventory_physical_counts', 0);
    }

    public function test_the_open_counts_read_is_scoped_to_the_callers_branch(): void
    {
        $this->openCount($this->damascus->id, 'MN-BK-101', 35, 30);
        $this->openCount($this->homs->id, 'MN-BK-102', 12, 11);
        $this->openCount($this->damascus->id, 'MN-ST-101', 80, 78)
            ->update(['applied_at' => now(), 'applied_by' => $this->employee->id]);

        $this->getJson('/api/accountant/inventory/reconciliation')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.item_code', 'MN-BK-101')
            ->assertJsonPath('data.0.branch_id', $this->damascus->id);
    }

    // ---- the guards every Accountant endpoint carries ------------------------------------

    public function test_all_three_endpoints_require_authentication(): void
    {
        // setUp() signs a caller in, so drop the resolved guards to get back to an
        // anonymous request. The bodies are empty on purpose: auth:sanctum runs before
        // the FormRequest, so a body that could never validate still answers 401 and not
        // 422 — which is itself the assertion that the middleware is in front of them.
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/accountant/inventory/adjustments', [])->assertStatus(401);
        $this->getJson('/api/accountant/inventory/reconciliation')->assertStatus(401);
        $this->postJson('/api/accountant/inventory/reconciliation/apply', [])->assertStatus(401);
    }

    public function test_an_account_with_no_employee_record_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/accountant/inventory/adjustments', [
            'itemId' => 'MN-BK-101',
            'branchId' => $this->damascus->id,
            'type' => InventoryAdjustmentType::DAMAGE->value,
            'quantityChange' => -1,
        ])->assertStatus(403)->assertJsonPath('status', false);

        $this->getJson('/api/accountant/inventory/reconciliation')
            ->assertStatus(403)->assertJsonPath('status', false);

        $this->postJson('/api/accountant/inventory/reconciliation/apply', [
            'branchId' => $this->damascus->id,
            'items' => [['itemId' => 'MN-BK-101', 'countedQty' => 1]],
        ])->assertStatus(403)->assertJsonPath('status', false);

        $this->assertSame(35, $this->stockAt($this->damascus->id, 'MN-BK-101'));
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertDatabaseCount('inventory_physical_counts', 0);
    }
}
