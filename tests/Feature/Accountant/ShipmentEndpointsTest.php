<?php

namespace Tests\Feature\Accountant;

use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\Shipment;
use App\Models\User;
use Database\Seeders\InventoryItemSeeder;
use Database\Seeders\InventoryStockSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The three shipment endpoints over HTTP.
 *
 * The ladder's arithmetic is pinned in ShipmentLifecycleTest; what is asserted here is
 * what only the HTTP layer can get wrong — the status codes, the envelope, the
 * root-level pagination block, and the branch of the authenticated caller reaching the
 * service at all.
 *
 * Every refusal is asserted twice: the code AND the database being untouched.
 */
class ShipmentEndpointsTest extends TestCase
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

        // InventoryItemSeeder flags the lowest-id branch as the warehouse.
        $this->seed([InventoryItemSeeder::class, InventoryStockSeeder::class]);
        $this->warehouse->refresh();

        $this->user = User::factory()->create();
        // The caller sits at the warehouse, so they are the branch that dispatches.
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->warehouse->id,
        ]);

        Sanctum::actingAs($this->user);
    }

    /** Sign in as somebody at another branch, for the cross-branch refusals. */
    private function actingAsBranch(Branch $branch): Employee
    {
        $user = User::factory()->create();
        $employee = Employee::factory()->create(['user_id' => $user->id, 'branch_id' => $branch->id]);

        Sanctum::actingAs($user);

        return $employee;
    }

    private function itemId(string $code): int
    {
        return InventoryItem::where('code', $code)->value('id');
    }

    private function quantity(string $code, Branch $branch): ?int
    {
        return InventoryStock::where('inventory_item_id', $this->itemId($code))
            ->where('branch_id', $branch->id)
            ->value('quantity');
    }

    /** A pending shipment out of the warehouse, raised the way the endpoint raises one. */
    private function pendingShipment(array $overrides = []): Shipment
    {
        $response = $this->postJson('/api/accountant/shipments', array_merge([
            'targetBranchId' => $this->damascus->id,
            'items' => [['itemId' => 'MN-BK-101', 'quantity' => 10]],
        ], $overrides))->assertStatus(201);

        return Shipment::findOrFail($response->json('data.id'));
    }

    // ---- GET /shipments ----------------------------------------------------------------

    public function test_the_board_answers_with_its_pagination_block(): void
    {
        $shipment = $this->pendingShipment();

        $this->getJson('/api/accountant/shipments')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.0.id', $shipment->id)
            ->assertJsonPath('data.0.code', 'SHP-'.$shipment->id)
            ->assertJsonPath('data.0.source_branch_name', 'Main warehouse')
            ->assertJsonPath('data.0.target_branch_name', 'Damascus')
            ->assertJsonPath('data.0.transfer_type', ShipmentTransferType::MAIN_TO_BRANCH->value)
            ->assertJsonPath('data.0.status', ShipmentStatus::PENDING->value)
            ->assertJsonPath('data.0.items.0.code', 'MN-BK-101')
            ->assertJsonPath('data.0.items.0.quantity', 10)
            // pagination is a ROOT-LEVEL sibling of data, matching CertificateController.
            ->assertJsonPath('pagination.total_items', 1)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonStructure(['pagination' => ['total_items', 'page_size', 'current_page', 'total_pages']]);
    }

    public function test_the_board_filters_by_status_and_by_either_side_of_the_transfer(): void
    {
        $toDamascus = $this->pendingShipment();
        $toHoms = $this->pendingShipment(['targetBranchId' => $this->homs->id]);

        $this->putJson("/api/accountant/shipments/{$toHoms->id}/status", [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])->assertOk();

        $this->getJson('/api/accountant/shipments?status=in_transit')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $toHoms->id);

        // Damascus is the TARGET of the first shipment and on neither side of the second.
        $this->getJson("/api/accountant/shipments?branchId={$this->damascus->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $toDamascus->id);
    }

    public function test_an_unrecognised_status_filter_is_refused_rather_than_answered_empty(): void
    {
        $this->pendingShipment();

        // Two reasons this is a 422 and not an empty page. A typo that reads as "no
        // shipments" is worse than one that reads as "no such status" — and `status` is
        // interpolated into the page's cache key, so an unbounded value lets a caller
        // mint Redis keys of any length they like.
        $this->getJson('/api/accountant/shipments?status=not_a_status')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_a_branch_may_read_a_board_it_is_not_on(): void
    {
        $this->pendingShipment();
        $this->actingAsBranch($this->homs);

        // Cross-branch visibility is the feature: watching what the warehouse has sent is
        // the point of a shipping board (spec §2.2).
        $this->getJson('/api/accountant/shipments')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ---- POST /shipments ---------------------------------------------------------------

    public function test_a_shipment_is_raised_out_of_the_callers_branch(): void
    {
        $response = $this->postJson('/api/accountant/shipments', [
            'targetBranchId' => $this->damascus->id,
            'shippingFeeUSD' => 25,
            'carrier' => 'Al-Fardous',
            'trackingNo' => 'TRK-9001',
            'items' => [
                ['itemId' => 'MN-BK-101', 'quantity' => 10],
                ['itemId' => $this->itemId('MN-ST-101'), 'quantity' => 20],
            ],
        ])->assertStatus(201)->assertJsonPath('status', true);

        $shipment = Shipment::findOrFail($response->json('data.id'));

        $this->assertSame('SHP-'.$shipment->id, $shipment->code);
        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'source_branch_id' => $this->warehouse->id,
            'target_branch_id' => $this->damascus->id,
            'transfer_type' => ShipmentTransferType::MAIN_TO_BRANCH->value,
            'status' => ShipmentStatus::PENDING->value,
            'tracking_no' => 'TRK-9001',
        ]);
        // 10 * 12.00 + 20 * 1.50, recomputed from the lines and never taken from the body.
        $response->assertJsonPath('data.items_value_usd', 150)
            ->assertJsonPath('data.shipping_fee_usd', 25)
            // The accessor, not a stored third column.
            ->assertJsonPath('data.total_amount_usd', 175);

        $this->assertDatabaseCount('shipment_items', 2);
        // Pending moves nothing.
        $this->assertSame(400, $this->quantity('MN-BK-101', $this->warehouse));
    }

    public function test_a_shipment_out_of_a_foreign_branch_is_refused_and_nothing_is_written(): void
    {
        $this->postJson('/api/accountant/shipments', [
            'sourceBranchId' => $this->damascus->id,
            'targetBranchId' => $this->homs->id,
            'items' => [['itemId' => 'MN-BK-101', 'quantity' => 1]],
        ])->assertStatus(403)->assertJsonPath('status', false);

        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseCount('shipment_items', 0);
    }

    public function test_an_unknown_item_and_an_unknown_branch_are_both_refused(): void
    {
        $this->postJson('/api/accountant/shipments', [
            'targetBranchId' => $this->damascus->id,
            'items' => [['itemId' => 'MN-XX-999', 'quantity' => 1]],
        ])->assertStatus(422);

        $this->postJson('/api/accountant/shipments', [
            'targetBranchId' => 999999,
            'items' => [['itemId' => 'MN-BK-101', 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('targetBranchId');

        $this->assertDatabaseCount('shipments', 0);
    }

    // ---- PUT /shipments/{id}/status ----------------------------------------------------

    public function test_the_ladder_walks_from_the_source_to_the_target(): void
    {
        $shipment = $this->pendingShipment();

        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', ShipmentStatus::IN_TRANSIT->value)
            ->assertJsonPath('status', true);

        $this->assertSame(390, $this->quantity('MN-BK-101', $this->warehouse));
        $this->assertNotNull($shipment->fresh()->dispatched_at);

        // Only the target may sign for it.
        $this->actingAsBranch($this->damascus);

        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::DELIVERED->value,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', ShipmentStatus::DELIVERED->value);

        // 35 seeded at every ordinary branch, plus the ten that arrived.
        $this->assertSame(45, $this->quantity('MN-BK-101', $this->damascus));
        $this->assertDatabaseCount('inventory_adjustments', 2);
    }

    public function test_a_backwards_transition_is_four_hundred_and_the_row_is_unchanged(): void
    {
        $shipment = $this->pendingShipment();
        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])->assertOk();

        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::PENDING->value,
        ])
            ->assertStatus(400)
            ->assertJsonPath('status', false);

        $this->assertSame(ShipmentStatus::IN_TRANSIT, $shipment->fresh()->status);
        $this->assertSame(390, $this->quantity('MN-BK-101', $this->warehouse));
        $this->assertDatabaseCount('inventory_adjustments', 1);
    }

    public function test_a_branch_on_neither_side_is_refused_and_nothing_moves(): void
    {
        $shipment = $this->pendingShipment();
        $this->actingAsBranch($this->homs);

        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])->assertStatus(403)->assertJsonPath('status', false);

        $this->assertSame(ShipmentStatus::PENDING, $shipment->fresh()->status);
        $this->assertSame(400, $this->quantity('MN-BK-101', $this->warehouse));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_a_dispatch_beyond_available_stock_is_refused_and_nothing_moves(): void
    {
        // MN-EQ-101 is the seeded low-stock item: 3 on the warehouse shelf.
        $shipment = $this->pendingShipment([
            'items' => [['itemId' => 'MN-EQ-101', 'quantity' => 100]],
        ]);

        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])->assertStatus(422);

        $this->assertSame(3, $this->quantity('MN-EQ-101', $this->warehouse));
        $this->assertSame(ShipmentStatus::PENDING, $shipment->fresh()->status);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_an_unknown_shipment_and_an_unknown_status_are_refused(): void
    {
        $shipment = $this->pendingShipment();

        $this->putJson('/api/accountant/shipments/999999/status', [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])->assertStatus(404);

        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => 'lost_in_the_post',
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        $this->assertSame(ShipmentStatus::PENDING, $shipment->fresh()->status);
    }

    // ---- the harness -------------------------------------------------------------------

    public function test_all_three_endpoints_require_authentication(): void
    {
        // setUp() signs a caller in, so drop the resolved guards to get back to an
        // anonymous request. Nothing is created first: auth:sanctum runs before the
        // controller, so a shipment id that does not exist still answers 401 and not 404
        // — which is itself the assertion that the middleware is in front of the route.
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/accountant/shipments')->assertStatus(401);
        $this->postJson('/api/accountant/shipments', ['targetBranchId' => $this->damascus->id])->assertStatus(401);
        $this->putJson('/api/accountant/shipments/1/status', ['status' => 'in_transit'])->assertStatus(401);
    }

    public function test_an_account_with_no_employee_record_is_refused_on_all_three(): void
    {
        $shipment = $this->pendingShipment();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/shipments')->assertStatus(403)->assertJsonPath('status', false);
        $this->postJson('/api/accountant/shipments', [
            'targetBranchId' => $this->damascus->id,
            'items' => [['itemId' => 'MN-BK-101', 'quantity' => 1]],
        ])->assertStatus(403);
        $this->putJson("/api/accountant/shipments/{$shipment->id}/status", [
            'status' => ShipmentStatus::IN_TRANSIT->value,
        ])->assertStatus(403);

        $this->assertDatabaseCount('shipments', 1);
        $this->assertSame(ShipmentStatus::PENDING, $shipment->fresh()->status);
    }
}
