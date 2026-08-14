<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TreasuryServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private MainTreasury $treasury;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        $this->treasury = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
    }

    private function service(): TreasuryService
    {
        return new TreasuryService(new ExchangeRateService);
    }

    public function test_a_mixed_currency_payment_converts_usd_at_the_current_rate(): void
    {
        $log = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Course fees', 'title' => 'Instalment',
            'description' => 'First instalment',
            'paid_usd' => 100, 'paid_syp_new' => 500000,
        ]);

        // 100 USD * 15000 + 500000 = 2,000,000 SYP-new
        $this->assertSame(2000000.0, (float) $log->amount);
        $this->assertSame(15000.0, (float) $log->rate_used);
    }

    public function test_income_raises_the_drawer_balance_and_expense_lowers_it(): void
    {
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 900000,
        ]);
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Maintenance', 'title' => 'Out', 'description' => 'out',
            'paid_usd' => 0, 'paid_syp_new' => 400000,
        ]);

        $this->assertSame(500000.0, (float) $this->treasury->fresh()->balance);
    }

    public function test_recorded_banknote_serials_are_persisted_against_the_log(): void
    {
        $log = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'Cash', 'description' => 'cash',
            'paid_usd' => 200, 'paid_syp_new' => 0,
            'banknotes' => [
                ['serial_number' => 'MB44219873A', 'denomination' => 100],
                ['serial_number' => 'MB44219874B', 'denomination' => 100],
            ],
        ]);

        $this->assertCount(2, $log->banknoteSerials()->get());
        $this->assertDatabaseHas('usd_banknote_serials', ['serial_number' => 'MB44219873A']);
    }

    public function test_reversing_writes_an_opposite_log_and_restores_the_balance(): void
    {
        $original = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 225000,
        ]);

        $reversal = $this->service()->reverse($original->id, $this->employee->id, 'wrong amount');

        $this->assertSame($original->id, $reversal->reversal_of_id);
        $this->assertSame(TreasuryLogType::EXPENSE->value, $reversal->transaction_type->value);
        $this->assertSame(0.0, (float) $this->treasury->fresh()->balance);
    }

    public function test_a_voucher_cannot_be_reversed_twice(): void
    {
        $original = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 225000,
        ]);
        $this->service()->reverse($original->id, $this->employee->id, 'first');

        $this->expectException(ValidationException::class);
        $this->service()->reverse($original->id, $this->employee->id, 'second');
    }

    public function test_closing_computes_the_discrepancy_against_the_real_log_sum(): void
    {
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 1000000,
        ]);

        $closure = $this->service()->close($this->branch->id, $this->employee->id, [
            'treasury_id' => $this->treasury->id,
            'closure_date' => now()->toDateString(),
            'actual_syp_new' => 950000,
        ]);

        $this->assertSame(1000000.0, (float) $closure->expected_syp_new);
        $this->assertSame(-50000.0, (float) $closure->discrepancy);   // drawer is short
        $this->assertTrue($closure->is_locked);
    }

    /**
     * Tasks 5-9 call record() directly and may hand over the enum instance rather than
     * ->value. A strict === against an enum is false, which previously booked income
     * into the drawer as an expense while the stored row still read 'income'.
     */
    public function test_an_enum_instance_transaction_type_moves_the_balance_the_right_way(): void
    {
        $log = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME,   // the instance, not ->value
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 750000,
        ]);

        $this->assertSame(TreasuryLogType::INCOME->value, $log->transaction_type->value);
        $this->assertSame(750000.0, (float) $this->treasury->fresh()->balance);
    }

    /**
     * currentRate() falls back to 1.0 so read paths never divide by zero. As a
     * multiplier that fallback books $100 as 100 SYP-new instead of 1,500,000 and
     * stamps rate_used = 1.00, so the receipt looks self-consistent and nothing
     * downstream can detect the error. The write must refuse instead.
     */
    public function test_a_usd_voucher_is_refused_when_no_exchange_rate_exists(): void
    {
        ExchangeRate::query()->delete();

        $this->expectException(ValidationException::class);

        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 100, 'paid_syp_new' => 0,
        ]);
    }

    public function test_a_pure_syp_voucher_still_works_with_no_exchange_rate(): void
    {
        ExchangeRate::query()->delete();

        $log = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 300000,
        ]);

        $this->assertSame(300000.0, (float) $log->amount);
        $this->assertSame(300000.0, (float) $this->treasury->fresh()->balance);
    }

    /** The FormRequest enforces min:0, but Tasks 5-9 call record() directly. */
    public function test_a_negative_leg_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => -500000,
        ]);
    }

    public function test_a_negative_usd_leg_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Fees', 'title' => 'Out', 'description' => 'out',
            'paid_usd' => -10, 'paid_syp_new' => 0,
        ]);
    }

    public function test_transactions_can_be_filtered_by_date_and_type(): void
    {
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 100,
        ]);
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Rent', 'title' => 'Out', 'description' => 'out',
            'paid_usd' => 0, 'paid_syp_new' => 50,
        ]);

        $page = $this->service()->transactions($this->branch->id, [
            'date' => now()->toDateString(), 'type' => TreasuryLogType::EXPENSE->value,
        ], 15);

        $this->assertCount(1, $page->items());
        $this->assertSame('Rent', $page->items()[0]->category);
    }
}
