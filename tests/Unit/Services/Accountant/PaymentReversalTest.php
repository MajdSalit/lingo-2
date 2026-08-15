<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\TreasuryCategory;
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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Reversing a student payment: the drawer, the receivable and the statement must all
 * move together.
 *
 * Two defects lived here. reverse() restored the drawer but left student_course.paid and
 * student_fines.paid_amount crediting money that had been handed back; and statement()
 * filtered on source_type/source_id while never reading transaction_type, so the
 * reversing entry was ADDED to the running balance and the student's debt shrank when
 * they took their money back.
 */
class PaymentReversalTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['require_100_dollar_serial' => false]);
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000000,
        ]);
    }

    private function finance(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    private function treasury(): TreasuryService
    {
        return new TreasuryService(new ExchangeRateService);
    }

    private function pay(float $sypNew): MainTreasuryLog
    {
        return $this->finance()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => $sypNew, 'paid_usd' => 0]);
    }

    private function levy(float $amount = 375000): void
    {
        $this->finance()->adjust($this->student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => $amount, 'reason' => 'Late book return']);
    }

    private function drawer(): float
    {
        return (float) MainTreasury::withoutGlobalScopes()->first()->balance;
    }

    public function test_a_reversal_debits_the_statement_and_uncredits_the_enrolment(): void
    {
        $payment = $this->pay(400000);

        $this->treasury()->reverse($payment->id, $this->employee->id, 'Paid by the wrong student');

        // The drawer gave the notes back, and so did the receivable.
        $this->assertSame(0.0, $this->drawer());
        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);

        $statement = $this->finance()->statement($this->student->id);
        $rows = $statement['transactions'];

        $this->assertSame(['initial_fee', 'payment', 'reversal'], array_column($rows, 'type'));
        // The reversal DEBITS: -400,000, taking the balance back to the opening figure.
        // It used to credit, and the debt shrank to -200,000 on money handed back.
        $this->assertSame(-400000.0, $rows[2]['amount_syp_new']);
        $this->assertSame(-600000.0, $rows[1]['balance_syp_new']);
        $this->assertSame(-1000000.0, $rows[2]['balance_syp_new']);

        // The header agrees with its own rows, which is what it did not do before.
        $this->assertSame(0.0, $statement['total_paid_syp_new']);
        $this->assertSame(1000000.0, $statement['remaining_balance_syp_new']);
    }

    public function test_reversing_a_fine_collection_reopens_the_fine(): void
    {
        $this->levy();
        $collection = $this->pay(375000);

        $this->assertSame(TreasuryCategory::FINES->value, $collection->category);
        $this->assertSame(375000.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);

        $this->treasury()->reverse($collection->id, $this->employee->id, 'Cash returned');

        // The fine is outstanding again, and the course fee was never involved.
        $this->assertSame(0.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);
        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
        $this->assertSame(0.0, $this->drawer());

        $statement = $this->finance()->statement($this->student->id);
        $this->assertSame(1375000.0, $statement['remaining_balance_syp_new']);
        $this->assertSame(0.0, $statement['total_paid_syp_new']);
        $this->assertSame(-1375000.0, end($statement['transactions'])['balance_syp_new']);
    }

    public function test_reversing_one_leg_of_a_split_tender_leaves_the_other_alone(): void
    {
        $this->levy();
        // 375,000 to the fine, 125,000 to the fee, in two vouchers.
        $this->pay(500000);

        $feeLog = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('category', TreasuryCategory::COURSE_FEES->value)->firstOrFail();

        $this->treasury()->reverse($feeLog->id, $this->employee->id, 'Fee leg refunded');

        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
        // The fine leg was not reversed, so its allocation stands.
        $this->assertSame(375000.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);
        $this->assertSame(375000.0, $this->drawer());
    }

    public function test_the_oldest_fine_keeps_its_cash_when_only_the_newest_is_reversed(): void
    {
        $this->levy(100000);
        $this->levy(200000);
        $this->pay(300000);

        $collection = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('category', TreasuryCategory::FINES->value)->where('amount', '>', 0)->firstOrFail();

        $this->treasury()->reverse($collection->id, $this->employee->id, 'Cash returned');

        $fines = StudentFine::withoutGlobalScope('branch')->orderBy('id')->get();
        $this->assertSame(0.0, (float) $fines[0]->paid_amount);
        $this->assertSame(0.0, (float) $fines[1]->paid_amount);
    }

    public function test_a_voucher_that_is_not_a_student_payment_reverses_untouched(): void
    {
        $this->pay(400000);

        // A manual expense voucher: no source at all.
        $manual = $this->treasury()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Maintenance', 'title' => 'Aircon repair',
            'description' => 'Hall B', 'paid_syp_new' => 100000,
        ]);

        // And a voucher under a different source_type that happens to carry a numeric id
        // equal to the enrolment's — Task 7 adds more of these.
        $foreign = $this->treasury()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => TreasuryCategory::COURSE_FEES->value, 'title' => 'Something else',
            'description' => 'Not a student payment', 'paid_syp_new' => 50000,
            'source_type' => 'certificate_request', 'source_id' => $this->enrolment->id,
        ]);

        $this->treasury()->reverse($manual->id, $this->employee->id, 'Wrong amount');
        $this->treasury()->reverse($foreign->id, $this->employee->id, 'Wrong amount');

        // Only the student payment ever credited the enrolment, and neither reversal
        // touched it.
        $this->assertSame(400000.0, (float) $this->enrolment->fresh()->paid);
        $this->assertSame(400000.0, $this->drawer());
    }

    public function test_the_reversal_clamps_at_zero_and_notes_the_shortfall(): void
    {
        $payment = $this->pay(400000);

        // Something else already took the credit away — a withdrawal settlement, say.
        // The reversal must not drive `paid` negative to force the books to balance.
        $this->enrolment->update(['paid' => 100000]);

        $reversal = $this->treasury()->reverse($payment->id, $this->employee->id, 'Refunded');

        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
        $this->assertStringContainsString('note:', $reversal->description);
    }

    /**
     * Documents current policy rather than endorsing it: whether a cashier keeps the
     * collection commission on fine cash later handed back is an open question for the
     * repo owner. If the answer becomes "claw it back", this test changes with it.
     */
    public function test_the_collection_commission_is_deliberately_left_in_place(): void
    {
        DB::table('commission_rules')->insert([
            'name' => 'Fine collection commission', 'trigger_action' => 'fine.collected',
            'calculation_type' => 'percentage', 'default_value' => 5.00,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->levy();
        $collection = $this->pay(375000);

        $this->treasury()->reverse($collection->id, $this->employee->id, 'Cash returned');

        $this->assertDatabaseHas('employee_ledgers', [
            'employee_id' => $this->employee->id, 'amount' => 18750.00,
        ]);
    }

    /**
     * A lock-ORDER regression guard. It is not, and cannot be, a deadlock reproduction.
     *
     * recordPayment() takes its row locks enrolment -> fines -> treasury. reverse() used
     * to take the treasury FIRST and only afterwards reach the student tables, so a
     * payment and a reversal for the same student in the same branch could each end up
     * holding the row the other was waiting on. InnoDB breaks that cycle by killing one
     * side with SQLSTATE 40001, which surfaces as a 500 on a rolled-back money movement.
     * "Reverse the mis-keyed payment, then take it again" is the primary use for
     * reversal, so the pairing is not exotic.
     *
     * WHAT THIS PROVES: that reverse() first touches student_course, then student_fines,
     * then main_treasuries. On MySQL each of those three reads is the lockForUpdate()
     * read, so first-touch order IS lock-acquisition order, and re-inverting the hoist
     * flips the sequence and fails here.
     *
     * WHAT IT DOES NOT PROVE: that no deadlock occurs. A real one needs two concurrent
     * connections and this suite is single-process, so the cycle itself is untestable
     * here. The assertion guards the one invariant that prevents it.
     *
     * SQLite compiles `for update` away, so the secondary assertion that these really are
     * locking reads runs on MySQL only. The ordering assertion runs on both drivers.
     */
    public function test_a_reversal_takes_its_locks_in_the_same_order_a_payment_does(): void
    {
        $this->levy();
        // A fine collection, so all three tables are in play: a course-fee reversal never
        // reaches student_fines and would leave the middle of the order unobserved.
        $collection = $this->pay(375000);

        $tables = ['student_course', 'student_fines', 'main_treasuries'];
        $touched = [];

        DB::listen(function ($query) use (&$touched, $tables) {
            foreach ($tables as $table) {
                // First touch only: the lock is taken on the first read and held to
                // commit, so later reads of the same table say nothing about ordering.
                if (! isset($touched[$table]) && preg_match('/\bfrom\s+[`"]'.$table.'[`"]/i', $query->sql)) {
                    $touched[$table] = $query->sql;
                }
            }
        });

        $this->treasury()->reverse($collection->id, $this->employee->id, 'Cash returned');

        $this->assertSame($tables, array_keys($touched),
            'reverse() must acquire its row locks in the same order recordPayment() does '
            .'(enrolment -> fines -> treasury), or the two deadlock against each other.');

        if (DB::connection()->getDriverName() === 'mysql') {
            foreach ($touched as $table => $sql) {
                $this->assertStringContainsString('for update', $sql,
                    "{$table} was read without a row lock, so ordering it buys nothing.");
            }
        }
    }

    /**
     * main_treasury_logs.description is varchar(255); reversal_reason validates to 1000.
     * Something has to give, and it must not be the note.
     *
     * The old guard appended the shortfall note "only when the column can hold it", so a
     * 240-character reason silently threw the note away — and the note is the ONLY record
     * anywhere that a reversal could not be fully absorbed. It is the reason that gets
     * cut now.
     */
    public function test_a_long_reason_never_costs_the_shortfall_note(): void
    {
        $payment = $this->pay(400000);
        // Something else already took the credit away, so the reversal cannot absorb it
        // all and has a note to carry.
        $this->enrolment->update(['paid' => 100000]);

        $reason = str_repeat('a', 240);
        $reversal = $this->treasury()->reverse($payment->id, $this->employee->id, $reason);
        $stored = $reversal->fresh()->description;

        $this->assertStringContainsString('note: only 100000 of 400000', $stored,
            'the shortfall note must survive a long reason — it is the only record of it anywhere');
        $this->assertLessThanOrEqual(255, mb_strlen($stored));
        // The reason is cut, not dropped: the head of it is still readable.
        $this->assertStringStartsWith(str_repeat('a', 100), $stored);
    }

    /**
     * The other half of the same column mismatch, and the more severe one: with no
     * shortfall the old code passed the reason through whole, so a reason between 256 and
     * 1000 characters aborted the INSERT under MySQL strict mode and rolled back a
     * legitimate reversal — the drawer stayed wrong and the cashier saw a 500.
     */
    public function test_an_over_long_reason_cannot_abort_the_insert(): void
    {
        $payment = $this->pay(400000);

        $reversal = $this->treasury()->reverse($payment->id, $this->employee->id, str_repeat('b', 900));

        $this->assertLessThanOrEqual(255, mb_strlen($reversal->fresh()->description));
        $this->assertSame(0.0, $this->drawer());
    }

    /**
     * A CHARACTERISATION test. It is green before and after the docblock correction it
     * accompanies, because the behaviour is deliberately unchanged — do not read it as
     * proof of a fix.
     *
     * It exists because reverseStudentCredit()'s docblock claimed the exact opposite of
     * this: that a levy reverses cleanly "because nothing on the student's side was moved
     * when it was written". adjust() moves plenty — it creates the student_fines row that
     * IS the receivable. Reversing the levy voucher hits the $amount <= 0 guard and
     * returns, so the fine stands: the accountant sees the levy reversed and the student
     * still owes it.
     *
     * Whether that is right is a policy question for the repo owner. Pinning it means
     * whoever answers has to change this test deliberately, and the docblock cannot drift
     * back to being wrong unnoticed.
     */
    public function test_reversing_a_fine_levy_leaves_the_fine_standing(): void
    {
        $this->levy(375000);

        // The levy's own voucher: FINES, but zero cash — the collection voucher for the
        // same fine would carry the money.
        $levy = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('category', TreasuryCategory::FINES->value)->where('amount', 0)->firstOrFail();

        $this->treasury()->reverse($levy->id, $this->employee->id, 'Levied in error');

        $fine = StudentFine::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(375000.0, (float) $fine->amount);
        $this->assertNull($fine->deleted_at, 'reversing a levy does not write the fine off');

        // Still owed on the statement: 1,000,000 course fee + the 375,000 fine.
        $this->assertSame(1375000.0,
            $this->finance()->statement($this->student->id)['remaining_balance_syp_new']);

        // And the drawer never moved, in either direction: the levy carried no cash.
        $this->assertSame(0.0, $this->drawer());
    }
}
