<?php

namespace Tests\Feature\Admin;

use App\Enums\TreasuryLogType;
use App\Models\AdminTreasury;
use App\Models\AdminTreasuryLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin "Finanace" contract, task 5 — the cashbox.
 *
 * THIS SURFACE MOVES MONEY. Every write assertion checks the BALANCE, not only the
 * status code: a refused write must leave the treasury exactly where it was, and a
 * successful one must move the balance and write the log row together.
 */
class CashboxEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $user;

    private Employee $employee;

    private AdminTreasury $treasury;

    private MainTreasury $mainTreasury;

    private User $otherUser;

    private MainTreasury $otherMainTreasury;

    private int $logCountBefore;

    private int $mainLogsBefore;

    private int $adminLogsBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->branch->id,
        ]);

        // BelongsToBranch never sets branch_id on insert, so every create() here names
        // it explicitly — and withoutGlobalScopes() because setUp runs unauthenticated.
        $this->treasury = AdminTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'employee_id' => $this->employee->id,
            'name' => 'Admin cashbox',
            'balance' => 7900000,
        ]);

        $this->mainTreasury = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id,
            'employee_id' => $this->employee->id,
            'name' => 'Main drawer',
            'balance' => 5000000,
        ]);

        // Two admin logs dated today. The receipt is written LAST so it is the newest
        // row and therefore items.0 under the list's `latest('id')` ordering.
        AdminTreasuryLog::create([
            'branch_id' => $this->branch->id,
            'admin_treasury_id' => $this->treasury->id,
            'employee_id' => $this->employee->id,
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'amount' => 20000,
            'description' => 'Daily expenses',
        ]);
        AdminTreasuryLog::create([
            'branch_id' => $this->branch->id,
            'admin_treasury_id' => $this->treasury->id,
            'employee_id' => $this->employee->id,
            'transaction_type' => TreasuryLogType::INCOME->value,
            'amount' => 650000,
            'description' => 'Course payment',
        ]);

        // The USD side of the cashbox lives on main_treasury_logs (spec §1 decision 9).
        MainTreasuryLog::create([
            'branch_id' => $this->branch->id,
            'treasury_id' => $this->mainTreasury->id,
            'employee_id' => $this->employee->id,
            'transaction_type' => TreasuryLogType::INCOME->value,
            'amount' => 1500000,
            'paid_usd' => 100,
            'paid_syp_new' => 0,
            'rate_used' => 15000,
            'description' => 'USD tuition',
        ]);

        $otherBranch = Branch::factory()->create();
        $this->otherUser = User::factory()->create();
        $otherEmployee = Employee::factory()->create([
            'user_id' => $this->otherUser->id,
            'branch_id' => $otherBranch->id,
        ]);
        $this->otherMainTreasury = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $otherBranch->id,
            'employee_id' => $otherEmployee->id,
            'name' => 'Other main drawer',
            'balance' => 1234500,
        ]);

        $this->logCountBefore = 2;
        $this->adminLogsBefore = 2;
        $this->mainLogsBefore = 1;
    }

    /**
     * A money matcher for assertJsonPath.
     *
     * json_encode() writes a whole-number float without its decimal point, so 7900000.0
     * decodes back as an INT and the plan's `assertJsonPath(..., 7900000.0)` — a strict
     * assertSame — could never pass. A closure compares numerically with a tolerance.
     */
    private function money(float $expected): \Closure
    {
        return fn ($actual) => is_numeric($actual) && abs((float) $actual - $expected) < 0.01;
    }

    public function test_index_returns_the_summary_and_the_four_column_split(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getCashbox')
            ->assertOk()
            ->assertJsonPath('message', 'Cashbox data retrieved successfully.')
            // A whole-number float round-trips through JSON as an INT, so the plan's
            // `7900000.0` was unsatisfiable. Compared with a tolerance instead: both
            // sides come out of decimal columns and an exact test on a float would fail
            // a matching drawer over a rounding artefact.
            ->assertJsonPath('data.summary.currentBalanceSYP', $this->money(7900000))
            ->assertJsonPath('data.items.0.receiptsSYP', $this->money(650000))
            // Three of the four money columns are null on any given row.
            ->assertJsonPath('data.items.0.paymentsSYP', null)
            ->assertJsonPath('data.items.0.receiptsUSD', null);
    }

    public function test_todays_transaction_count_counts_only_today(): void
    {
        $old = AdminTreasuryLog::create([
            'branch_id' => $this->branch->id,
            'admin_treasury_id' => $this->treasury->id,
            'employee_id' => $this->employee->id,
            'transaction_type' => TreasuryLogType::INCOME->value,
            'amount' => 1000,
            'description' => 'Three days ago',
        ]);
        // created_at/updated_at are not fillable, so the plan's inline create() would
        // have silently dated this row TODAY and the assertion below could never fail.
        $old->forceFill([
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ])->save();

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getCashbox')
            ->assertJsonPath('data.summary.todayTransactionsCount', 2);
    }

    public function test_a_receipt_credits_the_balance_and_writes_one_log_row(): void
    {
        $before = (float) $this->treasury->balance;

        Sanctum::actingAs($this->user);

        $this->postJson('/api/addTransaction', [
            'transactionType' => 'Receipt', 'amount' => 650000, 'currency' => 'SYP',
            'paymentStatus' => 'Paid', 'date' => '2025-08-11', 'description' => 'Course payment',
        ])->assertOk()->assertJsonPath('message', 'Transaction added successfully.');

        $this->assertEqualsWithDelta($before + 650000, $this->treasury->fresh()->balance, 0.01);
        $this->assertDatabaseHas('admin_treasury_logs', [
            'admin_treasury_id' => $this->treasury->id,
            'transaction_type' => TreasuryLogType::INCOME->value,
            'amount' => 650000, 'description' => 'Course payment',
        ]);
    }

    public function test_a_payment_debits_the_balance(): void
    {
        $before = (float) $this->treasury->fresh()->balance;

        Sanctum::actingAs($this->user);

        $this->postJson('/api/addTransaction', [
            'transactionType' => 'Payment', 'amount' => 20000, 'currency' => 'SYP',
            'paymentStatus' => 'Paid', 'date' => '2025-08-11', 'description' => 'Daily expenses',
        ])->assertOk();

        $this->assertEqualsWithDelta($before - 20000, $this->treasury->fresh()->balance, 0.01);
        $this->assertDatabaseHas('admin_treasury_logs', [
            'admin_treasury_id' => $this->treasury->id,
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'amount' => 20000, 'description' => 'Daily expenses',
        ]);
    }

    /** The balance and the log row move together or neither does. */
    public function test_a_failed_transaction_leaves_the_balance_untouched(): void
    {
        $before = (float) $this->treasury->fresh()->balance;

        Sanctum::actingAs($this->user);

        $this->postJson('/api/addTransaction', [
            'transactionType' => 'Receipt', 'amount' => -5, 'currency' => 'SYP',
            'paymentStatus' => 'Paid', 'date' => '2025-08-11', 'description' => 'bad',
        ])->assertStatus(422);

        $this->assertEqualsWithDelta($before, $this->treasury->fresh()->balance, 0.01);
        $this->assertDatabaseCount('admin_treasury_logs', $this->logCountBefore);
    }

    /** Handover: main treasury (the accountant's) -> admin treasury. Debit and credit once. */
    public function test_handover_moves_cash_from_the_main_treasury_to_the_admin_treasury(): void
    {
        $mainBefore = (float) $this->mainTreasury->balance;
        $adminBefore = (float) $this->treasury->balance;

        Sanctum::actingAs($this->user);

        $this->postJson('/api/cashbox/handover', [
            'amount' => 300000, 'currency' => 'SYP', 'description' => 'End of day handover',
        ])->assertOk();

        $this->assertEqualsWithDelta($mainBefore - 300000, $this->mainTreasury->fresh()->balance, 0.01);
        $this->assertEqualsWithDelta($adminBefore + 300000, $this->treasury->fresh()->balance, 0.01);

        // Exactly one log row on each side — not two, not zero.
        $this->assertDatabaseCount('main_treasury_logs', $this->mainLogsBefore + 1);
        $this->assertDatabaseCount('admin_treasury_logs', $this->adminLogsBefore + 1);
    }

    public function test_handover_refuses_more_than_the_main_treasury_holds(): void
    {
        $mainBefore = (float) $this->mainTreasury->balance;
        $adminBefore = (float) $this->treasury->balance;

        Sanctum::actingAs($this->user);

        $this->postJson('/api/cashbox/handover', [
            'amount' => $mainBefore + 1, 'currency' => 'SYP', 'description' => 'too much',
        ])->assertStatus(422);

        $this->assertEqualsWithDelta($mainBefore, $this->mainTreasury->fresh()->balance, 0.01);
        // Neither side moved, and neither side wrote a line claiming it had.
        $this->assertEqualsWithDelta($adminBefore, $this->treasury->fresh()->balance, 0.01);
        $this->assertDatabaseCount('main_treasury_logs', $this->mainLogsBefore);
        $this->assertDatabaseCount('admin_treasury_logs', $this->adminLogsBefore);
    }

    public function test_accountant_cashbox_reads_the_main_treasury_not_the_admins(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/finance/accountant-cashbox')
            ->assertOk()
            ->assertJsonPath('message', 'Cashbox data retrieved successfully.')
            ->assertJsonPath('data.summary.currentBalanceSYP', $this->money((float) $this->mainTreasury->balance))
            // The USD leg is real on this side of the house (spec §1 decision 9).
            ->assertJsonPath('data.summary.usdBalance', $this->money(100))
            ->assertJsonPath('data.items.0.receiptsUSD', $this->money(100))
            ->assertJsonPath('data.items.0.receiptsSYP', null);
    }

    public function test_accountant_cashbox_is_read_only_for_another_branch(): void
    {
        // The caller's branch only — a cashbox is not cross-branch like the shipping board.
        Sanctum::actingAs($this->otherUser);

        $this->getJson('/api/finance/accountant-cashbox')
            ->assertOk()
            ->assertJsonPath('data.summary.currentBalanceSYP', $this->money((float) $this->otherMainTreasury->balance));
    }
}
