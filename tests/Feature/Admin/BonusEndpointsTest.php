<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The four Bonuses endpoints over HTTP (spec §5.6).
 *
 * The assertions that matter are the ones about the two kinds of ledger row: the list
 * returns both, and edit/delete refuse a row carrying a `source_type` — a commission the
 * system earned from a `commission_rule` is not the admin's to restate (spec §1
 * decision 7). Each refusal asserts the ORIGINAL value survived, not merely that a 422
 * came back.
 */
class BonusEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private Employee $employee;

    private Employee $otherEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Aleppo']);

        // `users.middle_name` is NOT NULL, so the "no middle name" case is the empty
        // string — which array_filter in BonusResource drops just as it drops a null,
        // leaving 'Ahmad Ali' rather than 'Ahmad  Ali'.
        $this->user = User::factory()->create([
            'first_name' => 'Ahmad', 'middle_name' => '', 'last_name' => 'Ali',
        ]);
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->branch->id,
            'job_title' => 'Teacher',
        ]);

        $this->otherEmployee = Employee::factory()->create([
            'user_id' => User::factory()->create()->id,
            'branch_id' => $this->otherBranch->id,
        ]);
    }

    public function test_index_lists_both_hand_granted_and_auto_earned_rows(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 100, 'description' => 'Performance',
            'bonus_date' => '2026-05-05', 'created_by' => $this->employee->id,
        ]);
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 50, 'description' => 'Fine collection commission',
            'source_type' => 'main_treasury_log', 'source_id' => 7,
        ]);

        Sanctum::actingAs($this->user);
        $response = $this->getJson('/api/getBonuses');

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Bonuses retrieved successfully.')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.pagination.totalItems', 2);
    }

    /** Currency is SYP, overriding the contract's USD (spec §1 decision 8). */
    public function test_currency_is_always_syp(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
        ]);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getBonuses')->assertJsonPath('data.items.0.currency', 'SYP');
    }

    /** The full name is built explicitly — User has no `name` column. */
    public function test_employee_name_is_built_from_the_name_parts(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
        ]);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getBonuses')
            ->assertJsonPath('data.items.0.employeeName', 'Ahmad Ali')
            ->assertJsonPath('data.items.0.role', 'Teacher')
            ->assertJsonPath('data.items.0.reason', 'Performance');

        // Money is compared numerically, never with assertJsonPath: json_encode(100.0)
        // emits `100`, which decodes to an int, and assertJsonPath compares strictly.
        $this->assertEqualsWithDelta(
            100.0,
            $this->getJson('/api/getBonuses')->json('data.items.0.amount'),
            0.01,
        );
    }

    public function test_another_branchs_bonuses_are_not_listed(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->otherEmployee->id, 'branch_id' => $this->otherBranch->id,
            'amount' => 999, 'description' => 'Other branch', 'bonus_date' => '2026-05-05',
        ]);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getBonuses')->assertJsonCount(0, 'data.items');
    }

    public function test_store_writes_a_hand_granted_row(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/addBonus', [
            'role' => 'Teacher',
            'employeeId' => $this->employee->id,
            'amount' => 100,
            'currency' => 'SYP',
            'date' => '2026-05-05',
            'reason' => 'Performance',
        ]);

        $response->assertOk()->assertJsonPath('message', 'Bonus added successfully.');

        $this->assertDatabaseHas('employee_ledgers', [
            'employee_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 100,
            'description' => 'Performance',
            'created_by' => $this->employee->id,
            'source_type' => null,          // absence of a source is what marks it hand-granted
        ]);

        // Asserted through the cast, not as a raw column: SQLite writes a date column
        // back as '2026-05-05 00:00:00' where MySQL writes '2026-05-05', and the test
        // has to pass on both engines.
        $this->assertSame(
            '2026-05-05',
            EmployeeLedger::latest('id')->first()->bonus_date->toDateString(),
        );
    }

    /** A currency other than SYP is refused rather than silently dropped. */
    public function test_store_refuses_a_foreign_currency(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/addBonus', [
            'role' => 'Teacher', 'employeeId' => $this->employee->id,
            'amount' => 100, 'currency' => 'USD',
            'date' => '2026-05-05', 'reason' => 'Performance',
        ])->assertStatus(422)->assertJsonValidationErrors('currency');

        $this->assertDatabaseCount('employee_ledgers', 0);
    }

    public function test_update_changes_a_hand_granted_row(): void
    {
        $bonus = EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
        ]);

        Sanctum::actingAs($this->user);

        $this->putJson("/api/editBonus/{$bonus->id}", [
            'role' => 'Teacher', 'employeeId' => $this->employee->id,
            'amount' => 120, 'currency' => 'SYP',
            'date' => '2026-05-05', 'reason' => 'Performance and punctuality',
        ])->assertOk()->assertJsonPath('message', 'Bonus updated successfully.');

        $this->assertDatabaseHas('employee_ledgers', [
            'id' => $bonus->id, 'amount' => 120,
            'description' => 'Performance and punctuality',
        ]);
    }

    /** THE guard of spec §1 decision 7. An auto-earned commission is not the admin's to rewrite. */
    public function test_update_refuses_an_auto_earned_row(): void
    {
        $earned = EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 50, 'description' => 'Fine collection commission',
            'source_type' => 'main_treasury_log', 'source_id' => 7,
        ]);

        Sanctum::actingAs($this->user);

        $this->putJson("/api/editBonus/{$earned->id}", [
            'role' => 'Teacher', 'employeeId' => $this->employee->id,
            'amount' => 5000, 'currency' => 'SYP',
            'date' => '2026-05-05', 'reason' => 'nice try',
        ])->assertStatus(422)->assertJsonValidationErrors('bonusId');

        // Nothing written — assert the ORIGINAL value survives, not merely that it 422'd.
        $this->assertDatabaseHas('employee_ledgers', ['id' => $earned->id, 'amount' => 50]);
    }

    public function test_destroy_refuses_an_auto_earned_row(): void
    {
        $earned = EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 50, 'description' => 'commission',
            'source_type' => 'main_treasury_log', 'source_id' => 7,
        ]);

        Sanctum::actingAs($this->user);

        $this->deleteJson("/api/deleteBonus/{$earned->id}")->assertStatus(422);
        $this->assertNotSoftDeleted('employee_ledgers', ['id' => $earned->id]);
    }

    public function test_destroy_soft_deletes_a_hand_granted_row(): void
    {
        $bonus = EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
            'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
        ]);

        Sanctum::actingAs($this->user);

        $this->deleteJson("/api/deleteBonus/{$bonus->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Bonus deleted successfully.')
            ->assertJsonPath('data.bonusId', $bonus->id);

        $this->assertSoftDeleted('employee_ledgers', ['id' => $bonus->id]);
    }

    public function test_editing_another_branchs_bonus_is_refused(): void
    {
        $foreign = EmployeeLedger::create([
            'employee_id' => $this->otherEmployee->id, 'branch_id' => $this->otherBranch->id,
            'amount' => 999, 'description' => 'Other branch', 'bonus_date' => '2026-05-05',
        ]);

        Sanctum::actingAs($this->user);

        $this->putJson("/api/editBonus/{$foreign->id}", [
            'role' => 'Teacher', 'employeeId' => $this->otherEmployee->id,
            'amount' => 1, 'currency' => 'SYP', 'date' => '2026-05-05', 'reason' => 'x',
        ])->assertStatus(404);

        $this->assertDatabaseHas('employee_ledgers', ['id' => $foreign->id, 'amount' => 999]);
    }

    public function test_the_endpoints_require_authentication(): void
    {
        $this->getJson('/api/getBonuses')->assertStatus(401);
        $this->postJson('/api/addBonus', [])->assertStatus(401);
    }
}
