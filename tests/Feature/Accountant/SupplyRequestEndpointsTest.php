<?php

namespace Tests\Feature\Accountant;

use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Enums\SupplyRequestStatus;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\InventorySupplyRequest;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use Database\Seeders\InventoryItemSeeder;
use Database\Seeders\InventoryStockSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The four supply-request endpoints.
 *
 * Every refusal here is asserted twice: once on the status code, and once on the database
 * being untouched. Phase 1 shipped a treasury endpoint that answered 201 to a foreign
 * branch's id and permanently burned that drawer's one closure slot — a test that had
 * checked only the code would have passed against it.
 */
class SupplyRequestEndpointsTest extends TestCase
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

    /** An employee of some other branch, for the cross-branch refusals. */
    private function actingAsHoms(): Employee
    {
        $user = User::factory()->create();
        $employee = Employee::factory()->create([
            'user_id' => $user->id,
            'branch_id' => $this->homs->id,
        ]);

        Sanctum::actingAs($user);

        return $employee;
    }

    private function itemId(string $code): int
    {
        return InventoryItem::where('code', $code)->value('id');
    }

    /** A pending request raised BY Damascus against the warehouse, the ordinary case. */
    private function pendingRequest(array $overrides = []): InventorySupplyRequest
    {
        return InventorySupplyRequest::create(array_merge([
            'code' => 'REQ-TEST-'.uniqid(),
            'inventory_item_id' => $this->itemId('MN-BK-101'),
            'item_title' => 'كتاب اللغة الإنجليزية - المستوى الأول',
            'source_branch_id' => $this->warehouse->id,
            'target_branch_id' => $this->damascus->id,
            'requested_qty' => 20,
            'status' => SupplyRequestStatus::PENDING->value,
            'requested_by' => $this->employee->id,
        ], $overrides));
    }

    // ---- create ------------------------------------------------------------------------

    public function test_a_branch_raises_a_request_against_the_warehouse(): void
    {
        $response = $this->postJson('/api/accountant/inventory/requests', [
            'itemTitle' => 'كتاب اللغة الإنجليزية - المستوى الأول',
            'targetBranchId' => $this->damascus->id,
            'requestedQty' => 15,
            'reason' => 'نفاذ المخزون',
        ]);

        $response->assertStatus(201)->assertJsonPath('status', true);

        $this->assertDatabaseHas('inventory_supply_requests', [
            'target_branch_id' => $this->damascus->id,
            // Not named in the body: a branch asks the warehouse unless it says otherwise.
            'source_branch_id' => $this->warehouse->id,
            'requested_qty' => 15,
            'status' => SupplyRequestStatus::PENDING->value,
            'inventory_item_id' => $this->itemId('MN-BK-101'),
        ]);

        // The code is derived from the id, so it is only correct once the placeholder
        // written during the insert has been replaced.
        $created = InventorySupplyRequest::latest('id')->first();
        $this->assertSame('REQ-'.$created->id, $created->code);
    }

    public function test_a_request_may_name_its_item_by_catalogue_code(): void
    {
        $this->postJson('/api/accountant/inventory/requests', [
            'itemId' => 'MN-BK-101',
            'targetBranchId' => $this->damascus->id,
            'requestedQty' => 5,
        ])->assertStatus(201);

        $this->assertDatabaseHas('inventory_supply_requests', [
            'inventory_item_id' => $this->itemId('MN-BK-101'),
            'requested_qty' => 5,
        ]);
    }

    public function test_a_title_that_matches_no_catalogue_row_is_refused(): void
    {
        $this->postJson('/api/accountant/inventory/requests', [
            'itemTitle' => 'كتاب لا وجود له',
            'targetBranchId' => $this->damascus->id,
            'requestedQty' => 5,
        ])->assertStatus(422)->assertJsonValidationErrors('itemTitle');

        // A request pointing at nothing could never move a unit; approving it would
        // generate a shipment line with no item.
        $this->assertDatabaseCount('inventory_supply_requests', 0);
    }

    public function test_a_branch_may_not_raise_a_request_for_another_branch(): void
    {
        $this->postJson('/api/accountant/inventory/requests', [
            'itemId' => 'MN-BK-101',
            'targetBranchId' => $this->homs->id,
            'requestedQty' => 5,
        ])->assertStatus(403);

        $this->assertDatabaseCount('inventory_supply_requests', 0);
    }

    public function test_a_branch_may_not_request_stock_from_itself(): void
    {
        $this->postJson('/api/accountant/inventory/requests', [
            'itemId' => 'MN-BK-101',
            'targetBranchId' => $this->damascus->id,
            'sourceBranchId' => $this->damascus->id,
            'requestedQty' => 5,
        ])->assertStatus(422);

        $this->assertDatabaseCount('inventory_supply_requests', 0);
    }

    // ---- edit and cancel ---------------------------------------------------------------

    public function test_the_raising_branch_edits_a_pending_request(): void
    {
        $request = $this->pendingRequest();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}", [
            'requestedQty' => 20,
        ])->assertStatus(200);

        $this->assertSame(20, $request->fresh()->requested_qty);
    }

    public function test_an_approved_request_can_no_longer_be_edited(): void
    {
        $request = $this->pendingRequest(['status' => SupplyRequestStatus::APPROVED->value]);

        $this->putJson("/api/accountant/inventory/requests/{$request->id}", [
            'requestedQty' => 99,
        ])->assertStatus(409);

        // 409 is the contract's code here: the body is fine, the row's state refuses.
        $this->assertSame(20, $request->fresh()->requested_qty);
    }

    public function test_a_foreign_branch_may_not_edit_a_request(): void
    {
        $request = $this->pendingRequest();
        $this->actingAsHoms();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}", [
            'requestedQty' => 99,
        ])->assertStatus(403);

        $this->assertSame(20, $request->fresh()->requested_qty);
    }

    public function test_the_raising_branch_cancels_a_pending_request(): void
    {
        $request = $this->pendingRequest();

        $this->deleteJson("/api/accountant/inventory/requests/{$request->id}")
            ->assertStatus(200);

        $cancelled = InventorySupplyRequest::withTrashed()->find($request->id);
        // Both halves, or a restored row would read `pending` and look live again.
        $this->assertSame(SupplyRequestStatus::CANCELLED, $cancelled->status);
        $this->assertNotNull($cancelled->deleted_at);
    }

    public function test_a_foreign_branch_may_not_cancel_a_request(): void
    {
        $request = $this->pendingRequest();
        $this->actingAsHoms();

        $this->deleteJson("/api/accountant/inventory/requests/{$request->id}")
            ->assertStatus(403);

        $this->assertNull($request->fresh()->deleted_at);
    }

    public function test_an_unknown_request_is_not_found(): void
    {
        $this->putJson('/api/accountant/inventory/requests/999999', ['requestedQty' => 1])
            ->assertStatus(404);
    }

    // ---- action ------------------------------------------------------------------------

    /** The warehouse is the fulfiller, so approval is its call, not Damascus's. */
    private function actingAsWarehouse(): Employee
    {
        $user = User::factory()->create();
        $employee = Employee::factory()->create([
            'user_id' => $user->id,
            'branch_id' => $this->warehouse->id,
        ]);

        Sanctum::actingAs($user);

        return $employee;
    }

    public function test_approval_generates_one_pending_shipment_carrying_the_approved_quantity(): void
    {
        $request = $this->pendingRequest();
        $approver = $this->actingAsWarehouse();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'approve',
            'approvedQty' => 15,
        ])->assertStatus(200);

        $request->refresh();
        $this->assertSame(SupplyRequestStatus::APPROVED, $request->status);
        $this->assertSame(15, $request->approved_qty);
        $this->assertSame($approver->id, $request->actioned_by);
        $this->assertNotNull($request->actioned_at);

        $shipments = Shipment::where('inventory_supply_request_id', $request->id)->get();
        $this->assertCount(1, $shipments);

        $shipment = $shipments->first();
        $this->assertSame(ShipmentStatus::PENDING, $shipment->status);
        // Derived from the branches' warehouse flags, never taken from the client.
        $this->assertSame(ShipmentTransferType::MAIN_TO_BRANCH, $shipment->transfer_type);
        $this->assertSame($this->warehouse->id, $shipment->source_branch_id);
        $this->assertSame($this->damascus->id, $shipment->target_branch_id);

        $lines = ShipmentItem::where('shipment_id', $shipment->id)->get();
        $this->assertCount(1, $lines);
        $this->assertSame(15, $lines->first()->quantity);
        $this->assertSame($request->inventory_item_id, $lines->first()->inventory_item_id);
    }

    public function test_approving_without_a_quantity_ships_what_was_asked_for(): void
    {
        $request = $this->pendingRequest();
        $this->actingAsWarehouse();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'approve',
        ])->assertStatus(200);

        $this->assertSame(20, $request->fresh()->approved_qty);
        $this->assertSame(
            20,
            ShipmentItem::whereIn(
                'shipment_id',
                Shipment::where('inventory_supply_request_id', $request->id)->pluck('id')
            )->value('quantity')
        );
    }

    public function test_approval_moves_no_stock(): void
    {
        $request = $this->pendingRequest();
        $before = InventoryStock::where('branch_id', $this->warehouse->id)
            ->where('inventory_item_id', $request->inventory_item_id)
            ->value('quantity');

        $this->actingAsWarehouse();
        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'approve',
        ])->assertStatus(200);

        // Dispatch moves stock, not approval. The warehouse is free to approve today what
        // it will pick tomorrow.
        $this->assertSame($before, InventoryStock::where('branch_id', $this->warehouse->id)
            ->where('inventory_item_id', $request->inventory_item_id)
            ->value('quantity'));
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    public function test_rejection_stores_the_reason_and_creates_no_shipment(): void
    {
        $request = $this->pendingRequest();
        $this->actingAsWarehouse();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'reject',
            'rejectionReason' => 'لا يوجد مخزون كافٍ',
        ])->assertStatus(200);

        $request->refresh();
        $this->assertSame(SupplyRequestStatus::REJECTED, $request->status);
        $this->assertSame('لا يوجد مخزون كافٍ', $request->rejection_reason);
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_a_rejection_without_a_reason_is_refused(): void
    {
        $request = $this->pendingRequest();
        $this->actingAsWarehouse();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'reject',
        ])->assertStatus(422)->assertJsonValidationErrors('rejectionReason');

        $this->assertSame(SupplyRequestStatus::PENDING, $request->fresh()->status);
    }

    public function test_the_raising_branch_may_not_action_its_own_request(): void
    {
        $request = $this->pendingRequest();

        // Still acting as Damascus, who raised it. Approving your own request would let a
        // branch help itself to the warehouse.
        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'approve',
        ])->assertStatus(403);

        $this->assertSame(SupplyRequestStatus::PENDING, $request->fresh()->status);
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_an_already_actioned_request_cannot_be_actioned_again(): void
    {
        $request = $this->pendingRequest(['status' => SupplyRequestStatus::REJECTED->value]);
        $this->actingAsWarehouse();

        $this->putJson("/api/accountant/inventory/requests/{$request->id}/action", [
            'action' => 'approve',
        ])->assertStatus(409);

        $this->assertSame(SupplyRequestStatus::REJECTED, $request->fresh()->status);
        $this->assertDatabaseCount('shipments', 0);
    }
}
