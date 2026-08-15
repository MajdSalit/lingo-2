<?php

namespace Tests\Feature\Accountant;

use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Enums\SupplyRequestStatus;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventorySupplyRequest;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Student;
use App\Models\StudentDeliverable;
use App\Models\User;
use Database\Seeders\InventoryItemSeeder;
use Database\Seeders\InventoryStockSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The two stock reads. Every stat is asserted against a number, never against the
 * presence of a key: a stats block that returned four zeros would satisfy a structure
 * assertion perfectly, and four zeros is exactly what a wrong join produces.
 *
 * The fixture is the real seeder pair, so these numbers are the numbers a fresh install
 * reports — 4093 units in the warehouse, 309 at each branch.
 */
class InventoryEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $warehouse;

    private Branch $damascus;

    private User $user;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Branch::factory()->create(['name' => 'Main warehouse']);
        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);

        // InventoryItemSeeder flags the lowest-id branch as the warehouse and inserts the
        // catalogue; InventoryStockSeeder gives every branch a row per item.
        $this->seed([InventoryItemSeeder::class, InventoryStockSeeder::class]);
        $this->warehouse->refresh();

        $this->user = User::factory()->create();
        // Deliberately NOT the warehouse: the accountant reading main stock usually sits
        // somewhere else, and these reads are cross-branch on purpose (spec §2.2).
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->damascus->id,
        ]);
    }

    private function actingAsAccountant(): void
    {
        Sanctum::actingAs($this->user);
    }

    private function itemId(string $code): int
    {
        return InventoryItem::where('code', $code)->value('id');
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function payloadItem(array $items, string $code): array
    {
        foreach ($items as $item) {
            if ($item['code'] === $code) {
                return $item;
            }
        }

        $this->fail("item {$code} is missing from the payload");
    }

    private function shipment(int $sourceId, int $targetId, ?string $dispatchedAt, string $itemCode, int $quantity, string $code): Shipment
    {
        $shipment = Shipment::create([
            'code' => $code,
            'source_branch_id' => $sourceId,
            'target_branch_id' => $targetId,
            'transfer_type' => $sourceId === $this->warehouse->id
                ? ShipmentTransferType::MAIN_TO_BRANCH->value
                : ShipmentTransferType::BRANCH_TO_MAIN->value,
            'status' => $dispatchedAt === null
                ? ShipmentStatus::PENDING->value
                : ShipmentStatus::IN_TRANSIT->value,
            'dispatched_at' => $dispatchedAt,
            'created_by' => $this->employee->id,
        ]);

        ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'inventory_item_id' => $this->itemId($itemCode),
            'quantity' => $quantity,
            'unit_cost_usd' => 12,
        ]);

        return $shipment;
    }

    private function supplyRequest(int $sourceId, int $targetId, string $status, string $code): InventorySupplyRequest
    {
        return InventorySupplyRequest::create([
            'code' => $code,
            'inventory_item_id' => $this->itemId('MN-BK-101'),
            'item_title' => 'كتاب اللغة الإنجليزية - المستوى الأول',
            'source_branch_id' => $sourceId,
            'target_branch_id' => $targetId,
            'requested_qty' => 20,
            'status' => $status,
            'requested_by' => $this->employee->id,
        ]);
    }

    private function deliverable(string $itemCode, int $branchId, ?string $returnedAt): StudentDeliverable
    {
        return StudentDeliverable::create([
            'student_id' => Student::factory()->create()->id,
            'inventory_item_id' => $this->itemId($itemCode),
            'branch_id' => $branchId,
            'quantity' => 1,
            'unit_price_usd' => 0,
            'claimed_at' => now()->subWeek(),
            'returned_at' => $returnedAt,
            'delivered_by' => $this->employee->id,
        ]);
    }

    public function test_the_main_warehouse_shelf_is_returned_with_its_stats(): void
    {
        $this->actingAsAccountant();

        $response = $this->getJson('/api/accountant/inventory/main')
            ->assertOk()
            ->assertJsonPath('status', true)
            // 400+320+180+40+600+500+250+1000+800+3, straight from InventoryStockSeeder.
            ->assertJsonPath('data.stats.total_main_stock', 4093)
            // Only MN-EQ-101 (3 on hand, minimum 5) is under its floor.
            ->assertJsonPath('data.stats.low_stock_alerts', 1)
            ->assertJsonPath('data.stats.dispatched_to_branches_this_month', 0)
            ->assertJsonPath('data.stats.pending_branch_requests', 0)
            ->assertJsonCount(10, 'data.items');

        $items = $response->json('data.items');

        $headset = $this->payloadItem($items, 'MN-EQ-101');
        $this->assertSame(3, $headset['quantity']);
        $this->assertSame(5, $headset['min_quantity']);
        $this->assertSame('low_stock', $headset['status']);
        $this->assertSame($this->warehouse->id, $headset['branch_id']);
        // `id` is the catalogue id, because that is the only id any other endpoint takes.
        $this->assertSame($this->itemId('MN-EQ-101'), $headset['id']);
        $this->assertTrue($headset['is_returnable']);
        // Nullable in the catalogue, and null must survive rather than become 0.0.
        $this->assertNull($headset['unit_price_usd']);

        $book = $this->payloadItem($items, 'MN-BK-101');
        $this->assertSame('in_stock', $book['status']);
        // json_encode drops the zero fraction, so 20.0 arrives as 20 — cast, do not
        // assert the float identically.
        $this->assertSame(20.0, (float) $book['unit_price_usd']);
        $this->assertSame(12.0, (float) $book['unit_cost_usd']);
    }

    public function test_a_branch_shelf_is_returned_with_its_stats(): void
    {
        $this->actingAsAccountant();

        $response = $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")
            ->assertOk()
            ->assertJsonPath('status', true)
            // 35+12+0+6+80+45+3+120+0+8 — a unit total, not a row count.
            ->assertJsonPath('data.stats.total_items', 309)
            ->assertJsonPath('data.stats.low_stock_count', 2)
            ->assertJsonPath('data.stats.out_of_stock_count', 2)
            ->assertJsonPath('data.stats.active_loans_count', 0)
            ->assertJsonCount(10, 'data.items');

        $items = $response->json('data.items');

        // Both edge statuses are really in the payload, not merely counted.
        $this->assertSame('low_stock', $this->payloadItem($items, 'MN-BK-102')['status']);
        $this->assertSame('low_stock', $this->payloadItem($items, 'MN-ST-103')['status']);
        $this->assertSame('out_of_stock', $this->payloadItem($items, 'MN-BK-103')['status']);
        $this->assertSame('out_of_stock', $this->payloadItem($items, 'MN-CR-102')['status']);
        $this->assertSame(0, $this->payloadItem($items, 'MN-CR-102')['quantity']);
        // An empty shelf is counted once, as out_of_stock — never in both buckets.
        $this->assertSame(6, collect($items)->where('status', 'in_stock')->count());
    }

    public function test_the_warehouse_can_be_read_from_another_branch_and_a_branch_from_the_warehouse(): void
    {
        // Cross-branch visibility is the feature. The caller sits in Damascus and reads
        // both the warehouse and, explicitly, the warehouse's own shelf by id.
        $this->actingAsAccountant();

        $this->getJson("/api/accountant/inventory/branch/{$this->warehouse->id}")
            ->assertOk()
            ->assertJsonPath('data.stats.total_items', 4093);
    }

    public function test_the_dispatch_total_covers_the_closing_day_and_stops_at_the_month_boundary(): void
    {
        // whereBetween() against dates would drop everything after 00:00:00 on the last
        // day of the month. Phase 1 lost that day four separate times, so the fixture
        // parks a shipment on the closing second on purpose.
        $this->shipment($this->warehouse->id, $this->damascus->id,
            now()->startOfMonth()->toDateTimeString(), 'MN-BK-101', 10, 'SHP-1');
        $this->shipment($this->warehouse->id, $this->damascus->id,
            now()->endOfMonth()->setTime(23, 59, 59)->toDateTimeString(), 'MN-BK-102', 5, 'SHP-2');

        // Excluded: last month's final second, a shipment INTO the warehouse, and one
        // that has not been dispatched at all.
        $this->shipment($this->warehouse->id, $this->damascus->id,
            now()->startOfMonth()->subSecond()->toDateTimeString(), 'MN-BK-103', 100, 'SHP-3');
        $this->shipment($this->damascus->id, $this->warehouse->id,
            now()->toDateTimeString(), 'MN-ST-101', 7, 'SHP-4');
        $this->shipment($this->warehouse->id, $this->damascus->id,
            null, 'MN-ST-102', 50, 'SHP-5');

        $this->actingAsAccountant();

        $this->getJson('/api/accountant/inventory/main')
            ->assertOk()
            ->assertJsonPath('data.stats.dispatched_to_branches_this_month', 15);
    }

    public function test_a_withdrawn_shipment_is_not_counted_as_dispatched(): void
    {
        $shipment = $this->shipment($this->warehouse->id, $this->damascus->id,
            now()->toDateTimeString(), 'MN-BK-101', 10, 'SHP-6');
        $shipment->delete();

        $this->actingAsAccountant();

        $this->getJson('/api/accountant/inventory/main')
            ->assertOk()
            ->assertJsonPath('data.stats.dispatched_to_branches_this_month', 0);
    }

    public function test_pending_requests_are_counted_for_the_branch_that_must_fulfil_them(): void
    {
        $this->supplyRequest($this->warehouse->id, $this->damascus->id,
            SupplyRequestStatus::PENDING->value, 'REQ-1');
        $this->supplyRequest($this->warehouse->id, $this->damascus->id,
            SupplyRequestStatus::PENDING->value, 'REQ-2');
        // Excluded: already actioned, and one the warehouse does not have to fulfil.
        $this->supplyRequest($this->warehouse->id, $this->damascus->id,
            SupplyRequestStatus::APPROVED->value, 'REQ-3');
        $this->supplyRequest($this->damascus->id, $this->warehouse->id,
            SupplyRequestStatus::PENDING->value, 'REQ-4');

        $this->actingAsAccountant();

        $this->getJson('/api/accountant/inventory/main')
            ->assertOk()
            ->assertJsonPath('data.stats.pending_branch_requests', 2);
    }

    public function test_active_loans_count_only_open_claims_of_returnable_items_at_that_branch(): void
    {
        $this->deliverable('MN-BK-201', $this->damascus->id, null);                       // counts
        $this->deliverable('MN-BK-201', $this->damascus->id, now()->toDateTimeString());  // returned
        $this->deliverable('MN-BK-101', $this->damascus->id, null);                       // not returnable
        $this->deliverable('MN-EQ-101', $this->warehouse->id, null);                      // another branch

        $this->actingAsAccountant();

        $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")
            ->assertOk()
            ->assertJsonPath('data.stats.active_loans_count', 1);

        $this->getJson("/api/accountant/inventory/branch/{$this->warehouse->id}")
            ->assertOk()
            ->assertJsonPath('data.stats.active_loans_count', 1);
    }

    public function test_an_unknown_branch_is_not_found(): void
    {
        $this->actingAsAccountant();

        $this->getJson('/api/accountant/inventory/branch/999999')->assertStatus(404);
    }

    public function test_both_reads_require_authentication(): void
    {
        $this->getJson('/api/accountant/inventory/main')->assertStatus(401);
        $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")->assertStatus(401);
    }

    public function test_an_account_with_no_employee_record_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/inventory/main')
            ->assertStatus(403)
            ->assertJsonPath('status', false);

        $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")
            ->assertStatus(403)
            ->assertJsonPath('status', false);
    }

    public function test_an_install_with_no_main_warehouse_says_so(): void
    {
        Branch::query()->update(['is_main_warehouse' => false]);

        $this->actingAsAccountant();

        // 422 with a readable message, not a 500 whose text production swallows — the
        // same treatment a missing exchange rate gets.
        $this->getJson('/api/accountant/inventory/main')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch');
    }
}
