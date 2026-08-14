<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentStatementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    public function test_the_statement_opens_with_the_fee_then_lists_payments(): void
    {
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 4500000, 'paid_usd' => 0]);

        $statement = $this->service()->statement($this->student->id);

        $this->assertSame(6750000.0, $statement['total_fee_syp_new']);
        $this->assertSame(4500000.0, $statement['total_paid_syp_new']);
        $this->assertSame(2250000.0, $statement['remaining_balance_syp_new']);

        // Row 0 is the opening charge, row 1 the payment.
        $this->assertSame('initial_fee', $statement['transactions'][0]['type']);
        $this->assertSame(-6750000.0, $statement['transactions'][0]['amount_syp_new']);
        $this->assertSame('payment', $statement['transactions'][1]['type']);
        $this->assertSame(-2250000.0, $statement['transactions'][1]['balance_syp_new']);
    }

    public function test_a_fine_raises_the_total_owed(): void
    {
        $this->service()->adjust($this->student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => 375000, 'reason' => 'Late book return']);

        $statement = $this->service()->statement($this->student->id);

        $this->assertSame(7125000.0, $statement['total_fee_syp_new']);
        $this->assertSame(7125000.0, $statement['remaining_balance_syp_new']);
    }

    public function test_the_receipt_carries_the_rate_that_was_actually_applied(): void
    {
        // branches.require_100_dollar_serial defaults to TRUE in the migration, so a $100
        // note must arrive with its serial or recordPayment() refuses it. The brief's
        // version omitted the note and was rejected before it could reach the receipt.
        $log = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0, 'banknotes' => [
                ['serial_number' => 'HB07421399A', 'denomination' => 100],
            ]]);

        // The rate changes after the payment; the receipt must not follow it.
        ExchangeRate::create(['syp_new_rate' => 99999]);

        $receipt = $this->service()->receipt($log->id);

        $this->assertSame(15000.0, $receipt['payment_breakdown_syp']['exchange_rate_used']);
        $this->assertSame(100.0, $receipt['paid_amount_usd']);
        $this->assertStringContainsString((string) $log->id, $receipt['qr_code_data']);
    }

    /**
     * DOCUMENTS CURRENT BEHAVIOUR — it does not endorse it.
     *
     * A fine is modelled as a receivable: it raises student_course.total_price and books
     * a voucher with both cash legs at zero, so the voucher's `amount` is 0. That is the
     * right ledger model — no cash crossed the counter — but it leaves fine income
     * unattributable at BOTH ends of its life:
     *
     *   1. TreasuryService::dailyStats() reports fine_income_syp_new by summing `amount`
     *      WHERE category = fines. Every such row is 0, so the figure is structurally
     *      always 0 and the branch manager's "fines collected today" tile is dead.
     *   2. When the student later pays the fine, the payment goes through
     *      recordPayment(), which hardcodes category = course_fees. The cash is real but
     *      it lands in the wrong bucket, so it is not attributable to fines then either.
     *
     * Pinning it here so that whoever fixes the model has a failing test to work against
     * instead of discovering the hole in a month-end report. See the task-6 report.
     */
    public function test_fine_income_is_currently_unattributable_in_the_daily_stats(): void
    {
        $stats = fn () => (new TreasuryService(new ExchangeRateService))
            ->dailyStats($this->branch->id, now()->toDateString());

        $this->service()->adjust($this->student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => 375000, 'reason' => 'Late book return']);

        // A 375,000 fine was just levied, and the fines bucket reports nothing.
        $this->assertSame(0.0, $stats()['fine_income_syp_new']);

        // The student now pays exactly that fine, in cash.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 375000, 'paid_usd' => 0]);

        // The drawer sees the money, but it is filed under course_fees, so the fines
        // bucket is STILL empty. Nothing in the system can answer "how much of today's
        // income was fines?".
        $this->assertSame(375000.0, $stats()['today_income_syp_new']);
        $this->assertSame(0.0, $stats()['fine_income_syp_new']);
    }
}
