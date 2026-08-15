<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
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

    /**
     * student_fines.treasury_log_id is NULLABLE by design. statement() keyed its fine
     * rows off that column but summed EVERY fine into the header, so such a fine was
     * invisible in `transactions` while the totals counted it — the closing balance of
     * the rows and remaining_balance_syp_new disagreed by the whole fine.
     */
    public function test_a_fine_with_no_levy_voucher_is_listed_as_well_as_counted(): void
    {
        $enrolment = StudentCourse::withoutGlobalScopes()->firstOrFail();

        StudentFine::withoutGlobalScope('branch')->create([
            'branch_id' => $this->branch->id,
            'student_course_id' => $enrolment->id,
            'treasury_log_id' => null,
            'amount' => 375000, 'paid_amount' => 0,
            'reason' => 'Levied before the voucher existed',
            'issued_by' => $this->employee->id,
        ]);

        $statement = $this->service()->statement($this->student->id);
        $rows = $statement['transactions'];

        $this->assertSame(['initial_fee', 'fine'], array_column($rows, 'type'));
        $this->assertSame(-375000.0, $rows[1]['amount_syp_new']);

        // Rows and totals agree: the closing balance is the remaining balance.
        $this->assertSame(-7125000.0, $rows[1]['balance_syp_new']);
        $this->assertSame(7125000.0, $statement['remaining_balance_syp_new']);
        $this->assertSame(7125000.0, $statement['total_fee_syp_new']);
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
     * receipt() ran StudentCourse::findOrFail($log->source_id) on whatever voucher id it
     * was handed. Safe only while every other voucher carries a null source_id — Task 7
     * adds more source_type values, and a numeric source_id under another type would
     * render a confident, wrong student receipt.
     */
    public function test_a_voucher_that_is_not_a_student_payment_has_no_student_receipt(): void
    {
        $enrolment = StudentCourse::withoutGlobalScopes()->firstOrFail();

        $log = MainTreasuryLog::create([
            'branch_id' => $this->branch->id,
            'treasury_id' => MainTreasury::withoutGlobalScopes()->firstOrFail()->id,
            'employee_id' => $this->employee->id,
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'amount' => 100000, 'paid_usd' => 0, 'paid_syp_new' => 100000,
            'description' => 'Monthly rent', 'category' => 'rent',
            // The id collides with a real enrolment, which is exactly how the wrong
            // student's name would have reached the printed page.
            'source_type' => 'expense_claim', 'source_id' => $enrolment->id,
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is not a student payment');

        $this->service()->receipt($log->id);
    }

    /**
     * WAS a documentation test pinning the defect; Task 6b fixed it, so it is now the
     * regression cover for the fix.
     *
     * The hole it recorded: a fine raised student_course.total_price and booked a
     * voucher with both cash legs at zero, so `amount` was 0 and dailyStats() — which
     * sums `amount` WHERE category = fines — reported 0 forever. The student's later
     * payment then went through recordPayment(), which hardcoded category = course_fees,
     * so the real cash landed in the wrong bucket too. Fine income was unattributable at
     * both ends of its life.
     *
     * Now the levy is a student_fines row and the collection is its own FINES voucher
     * carrying the cash, so the bucket reports what was actually collected.
     */
    public function test_fine_income_reports_the_cash_actually_collected(): void
    {
        $stats = fn () => (new TreasuryService(new ExchangeRateService))
            ->dailyStats($this->branch->id, now()->toDateString());

        $this->service()->adjust($this->student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => 375000, 'reason' => 'Late book return']);

        // Levying is not collecting: no cash has crossed the counter yet.
        $this->assertSame(0.0, $stats()['fine_income_syp_new']);

        // The student now pays the fine and part of the course fee in one tender.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        // The whole tender is income, but only the fine part is fine income — the
        // question "how much of today's income was fines?" is answerable at last.
        $this->assertSame(500000.0, $stats()['today_income_syp_new']);
        $this->assertSame(375000.0, $stats()['fine_income_syp_new']);
    }

    /**
     * The source_type/source_id guard alone was not enough, because a reversal copies
     * BOTH from the payment it reverses. It sailed through and printed as a receipt: the
     * student's name and code above a positive total_amount_syp_new, for money that went
     * OUT of the drawer. Handed to a student it reads as a second payment; filed, it
     * double-counts one.
     *
     * Direction is what separates the two, so direction is what is checked.
     */
    public function test_a_reversal_has_no_student_receipt(): void
    {
        $payment = $this->service()->recordPayment($this->student->id, $this->branch->id,
            $this->employee->id, ['paid_syp_new' => 4500000, 'paid_usd' => 0]);

        $reversal = (new TreasuryService(new ExchangeRateService))
            ->reverse($payment->id, $this->employee->id, 'Paid by the wrong student');

        // It really does look like a student payment to the earlier guard.
        $this->assertSame('student_course', $reversal->source_type);
        $this->assertNotNull($reversal->source_id);

        // The original still prints — this refuses the reversal, not the pair.
        $this->assertSame(4500000.0, $this->service()->receipt($payment->id)['total_amount_syp_new']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("is the reversal of payment #{$payment->id}");

        $this->service()->receipt($reversal->id);
    }

    /**
     * The same direction check, reached by a voucher that is not a reversal: an expense
     * booked against an enrolment. The message must not call it a reversal.
     */
    public function test_an_expense_against_an_enrolment_has_no_student_receipt(): void
    {
        $enrolment = StudentCourse::withoutGlobalScopes()->firstOrFail();

        $refund = (new TreasuryService(new ExchangeRateService))
            ->record($this->branch->id, $this->employee->id, [
                'transaction_type' => TreasuryLogType::EXPENSE->value,
                'category' => 'refund', 'title' => 'Cash refund',
                'description' => 'Withdrew from the course', 'paid_syp_new' => 100000,
                'source_type' => 'student_course', 'source_id' => $enrolment->id,
            ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('pays money out');

        $this->service()->receipt($refund->id);
    }
}
