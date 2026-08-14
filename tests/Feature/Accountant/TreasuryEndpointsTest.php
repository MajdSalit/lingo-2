<?php

namespace Tests\Feature\Accountant;

use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TreasuryEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::factory()->create();
        $user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $branch->id,
        ]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
        Sanctum::actingAs($user);
    }

    private function postVoucher(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/accountant/treasury/transactions', array_merge([
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Maintenance', 'title' => 'Aircon repair',
            'description' => 'Hall B', 'paid_syp_new' => 900000,
        ], $overrides));
    }

    public function test_a_voucher_is_created_and_the_breakdown_comes_back(): void
    {
        $this->postVoucher(['paid_usd' => 10])
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.payments_breakdown.usd', 10)
            ->assertJsonPath('data.payments_breakdown.syp_new', 900000)
            ->assertJsonPath('data.total_amount_syp_new', 1050000)
            ->assertJsonMissingPath('data.payments_breakdown.syp_old');
    }

    public function test_the_list_returns_transactions_and_daily_stats(): void
    {
        $this->postVoucher();

        $this->getJson('/api/accountant/treasury/transactions?date='.now()->toDateString())
            ->assertOk()
            ->assertJsonCount(1, 'data.transactions')
            ->assertJsonPath('data.stats.today_expenses_syp_new', 900000)
            ->assertJsonStructure(['data' => ['stats' => ['cash_balance_syp_new',
                'today_income_syp_new', 'today_expenses_syp_new', 'fine_income_syp_new']]]);
    }

    public function test_editing_a_voucher_is_refused_by_policy(): void
    {
        $id = $this->postVoucher()->json('data.id');

        $this->putJson("/api/accountant/treasury/transactions/{$id}", ['title' => 'edited'])
            ->assertStatus(403)
            ->assertJsonPath('status', false);
    }

    public function test_a_voucher_can_be_reversed_once_and_only_once(): void
    {
        $id = $this->postVoucher()->json('data.id');

        $this->postJson("/api/accountant/treasury/transactions/{$id}/reverse",
            ['reversal_reason' => 'wrong amount'])
            ->assertOk()
            ->assertJsonPath('data.reversal_of_id', $id);

        $this->postJson("/api/accountant/treasury/transactions/{$id}/reverse",
            ['reversal_reason' => 'again'])
            ->assertStatus(422);
    }

    public function test_closing_reports_the_discrepancy(): void
    {
        $this->postVoucher([
            'transaction_type' => TreasuryLogType::INCOME->value, 'paid_syp_new' => 1000000,
        ]);

        $this->postJson('/api/accountant/treasury/closures', [
            'treasury_id' => MainTreasury::withoutGlobalScopes()->first()->id,
            'closure_date' => now()->toDateString(),
            'actual_syp_new' => 950000,
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.discrepancy_syp_new', -50000)
            ->assertJsonPath('data.is_locked', true);
    }

    /**
     * The exists: rule on treasury_id was unscoped, so an accountant could name another
     * branch's drawer and permanently burn its UNIQUE(treasury_id, closure_date) slot
     * for the day — after which the branch that owns the drawer could never close it.
     */
    public function test_closing_another_branchs_drawer_is_refused(): void
    {
        $otherBranch = Branch::factory()->create();
        $otherEmployee = Employee::factory()->create(['branch_id' => $otherBranch->id]);
        $foreignDrawer = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $otherBranch->id, 'employee_id' => $otherEmployee->id,
            'name' => 'Other branch drawer', 'balance' => 0,
        ]);

        $this->postJson('/api/accountant/treasury/closures', [
            'treasury_id' => $foreignDrawer->id,
            'closure_date' => now()->toDateString(),
            'actual_syp_new' => 1000,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('treasury_id');

        $this->assertDatabaseMissing('treasury_closures', ['treasury_id' => $foreignDrawer->id]);
    }

    public function test_banknote_serials_are_searchable(): void
    {
        $this->postVoucher([
            'transaction_type' => TreasuryLogType::INCOME->value,
            'paid_usd' => 100, 'paid_syp_new' => 0,
            'banknotes' => [['serial_number' => 'MB44219873A', 'denomination' => 100]],
        ])->assertStatus(201);

        $this->getJson('/api/accountant/treasury/usd-serials?serial_number=MB4421')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.serial_number', 'MB44219873A');
    }
}
