<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\TreasuryCategory;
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
 * Task 6b: a fine is its own receivable, cash is allocated across fines before the fee,
 * and collecting fine cash pays the cashier a commission.
 */
class StudentFineAllocationTest extends TestCase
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
            'paid' => 0, 'total_price' => 6750000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    /** RefreshDatabase runs no seeders, so the rule the commission looks up is made here. */
    private function commissionRule(string $type = 'percentage', float $value = 5.00): int
    {
        return DB::table('commission_rules')->insertGetId([
            'name' => 'Fine collection commission', 'trigger_action' => 'fine.collected',
            'calculation_type' => $type, 'default_value' => $value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function levy(float $amount = 375000, string $reason = 'Late book return'): void
    {
        $this->service()->adjust($this->student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => $amount, 'reason' => $reason]);
    }

    public function test_a_fine_becomes_its_own_record_and_leaves_the_course_fee_alone(): void
    {
        $this->levy();

        $fine = StudentFine::withoutGlobalScope('branch')->firstOrFail();

        $this->assertSame($this->enrolment->id, (int) $fine->student_course_id);
        $this->assertSame(375000.0, (float) $fine->amount);
        $this->assertSame(0.0, (float) $fine->paid_amount);
        $this->assertSame($this->employee->id, (int) $fine->issued_by);
        $this->assertSame('Late book return', $fine->reason);

        // The levy voucher is the audit trail, and the fine points at it.
        $log = MainTreasuryLog::withoutGlobalScope('branch')->findOrFail($fine->treasury_log_id);
        $this->assertSame(0.0, (float) $log->amount);
        $this->assertSame(TreasuryCategory::FINES->value, $log->category);

        // THE POINT OF THE TASK: the course fee is untouched, so fee and fine stay
        // distinguishable and the fine part of a later payment is identifiable.
        $this->assertSame(6750000.0, (float) $this->enrolment->fresh()->total_price);
    }

    public function test_a_payment_settles_the_fine_first_and_writes_a_voucher_per_part(): void
    {
        $this->levy();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        $logs = MainTreasuryLog::withoutGlobalScope('branch')->where('amount', '>', 0)->get();
        $this->assertCount(2, $logs);

        $fineLog = $logs->firstWhere('category', TreasuryCategory::FINES->value);
        $feeLog = $logs->firstWhere('category', TreasuryCategory::COURSE_FEES->value);

        $this->assertSame(375000.0, (float) $fineLog->amount);
        $this->assertSame(125000.0, (float) $feeLog->amount);

        // The fine is settled and only the remainder credited the course fee.
        $this->assertSame(375000.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);
        $this->assertSame(125000.0, (float) $this->enrolment->fresh()->paid);
    }

    public function test_a_fine_only_payment_writes_no_zero_amount_fee_voucher(): void
    {
        $this->levy();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 375000, 'paid_usd' => 0]);

        // Two rows in total: the zero-cash levy, and the one collection voucher. No
        // empty course_fees voucher was written for the part that had no cash.
        $this->assertSame(2, MainTreasuryLog::withoutGlobalScope('branch')->count());
        $this->assertSame(0, MainTreasuryLog::withoutGlobalScope('branch')
            ->where('category', TreasuryCategory::COURSE_FEES->value)->count());

        $this->assertSame(375000.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);
        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
    }

    public function test_a_usd_tender_is_split_across_both_vouchers_at_the_booked_rate(): void
    {
        $this->levy();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0, 'banknotes' => [
                ['serial_number' => 'MB44219873A', 'denomination' => 100],
            ]]);

        $logs = MainTreasuryLog::withoutGlobalScope('branch')->where('amount', '>', 0)->get();
        $fineLog = $logs->firstWhere('category', TreasuryCategory::FINES->value);
        $feeLog = $logs->firstWhere('category', TreasuryCategory::COURSE_FEES->value);

        // $25 covers the 375,000 fine at 15,000; the other $75 is course fee.
        $this->assertSame(25.0, (float) $fineLog->paid_usd);
        $this->assertSame(375000.0, (float) $fineLog->amount);
        $this->assertSame(75.0, (float) $feeLog->paid_usd);
        $this->assertSame(1125000.0, (float) $feeLog->amount);

        // The legs sum back to exactly what was tendered, so the drawer moved by the
        // tender and not by a rounded reconstruction of it.
        $this->assertSame(100.0, (float) $logs->sum('paid_usd'));
        $this->assertSame(1500000.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);

        // A physical note cannot be split, so its serial sits on one voucher.
        $this->assertDatabaseHas('usd_banknote_serials', [
            'treasury_log_id' => $feeLog->id, 'serial_number' => 'MB44219873A',
        ]);
    }

    public function test_the_overpayment_gate_counts_unsettled_fines_as_owed(): void
    {
        $this->levy();

        // 6,750,000 fee + 375,000 fine. Before Task 6b the fine lived inside total_price;
        // now it does not, so a gate reading total_price alone would refuse this.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 7125000, 'paid_usd' => 0]);

        $this->assertSame(6750000.0, (float) $this->enrolment->fresh()->paid);
        $this->assertSame(375000.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);
    }

    public function test_the_commission_lands_in_the_ledger_at_the_default_rate(): void
    {
        $this->commissionRule();
        $this->levy();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        $fineLog = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('category', TreasuryCategory::FINES->value)->where('amount', '>', 0)->firstOrFail();

        // 5% of the FINE part (375,000), not of the 500,000 tendered.
        $this->assertDatabaseHas('employee_ledgers', [
            'employee_id' => $this->employee->id,
            'amount' => 18750.00,
            'source_type' => 'main_treasury_log',
            'source_id' => $fineLog->id,
        ]);
    }

    public function test_an_employee_override_beats_the_default_rate(): void
    {
        $ruleId = $this->commissionRule();
        DB::table('employee_commission_rule')->insert([
            'employee_id' => $this->employee->id, 'commission_rule_id' => $ruleId,
            'override_value' => 10.00, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->levy();
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 375000, 'paid_usd' => 0]);

        // 10% not 5%.
        $this->assertDatabaseHas('employee_ledgers', ['amount' => 37500.00]);
        $this->assertDatabaseMissing('employee_ledgers', ['amount' => 18750.00]);
    }

    public function test_a_flat_rate_rule_pays_its_value_rather_than_a_percentage(): void
    {
        $this->commissionRule('flat_rate', 5000.00);
        $this->levy();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 375000, 'paid_usd' => 0]);

        $this->assertDatabaseHas('employee_ledgers', ['amount' => 5000.00]);
    }

    public function test_a_fine_free_payment_pays_no_commission(): void
    {
        $this->commissionRule();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        $this->assertDatabaseCount('employee_ledgers', 0);
        // And exactly one voucher, under course_fees.
        $this->assertSame(1, MainTreasuryLog::withoutGlobalScope('branch')->count());
    }

    public function test_a_missing_commission_rule_does_not_break_the_payment(): void
    {
        // No commission_rules row at all — a configuration gap, not a reason to refuse
        // a student's money.
        $this->levy();

        $log = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 375000, 'paid_usd' => 0]);

        $this->assertSame(375000.0, (float) $log->amount);
        $this->assertSame(375000.0, (float) StudentFine::withoutGlobalScope('branch')->first()->paid_amount);
        $this->assertDatabaseCount('employee_ledgers', 0);
    }

    public function test_cash_spills_from_the_oldest_fine_onto_the_next(): void
    {
        $this->levy(100000, 'First');
        $this->levy(200000, 'Second');

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 250000, 'paid_usd' => 0]);

        $fines = StudentFine::withoutGlobalScope('branch')->orderBy('id')->get();

        // Oldest first: the 100,000 is settled outright, the 200,000 takes the rest.
        $this->assertSame(100000.0, (float) $fines[0]->paid_amount);
        $this->assertSame(150000.0, (float) $fines[1]->paid_amount);
        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
    }

    /**
     * $fineUsd is rounded to 2 dp, so at a rate of 15,000 the fine leg can be priced up
     * to 75 SYP under what the split intended and the fee leg over by the same amount.
     *
     * Measured before the clamp: the fine sat at 49,950/50,000 and the enrolment at
     * 700,050/700,000. Nothing was lost and every aggregate read zero, but the fine
     * never reached settled and, because remaining was 0, no further payment could
     * reach it — it could never be closed.
     */
    public function test_a_usd_tender_the_rate_cannot_divide_evenly_still_settles_the_fine(): void
    {
        $this->enrolment->update(['total_price' => 700000]);
        $this->levy(50000);

        // Exactly $50 at 15,000 = 750,000 = the 700,000 fee plus the 50,000 fine, and
        // 50,000 / 15,000 is $3.3333… — a figure two decimal places cannot hold.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 50, 'paid_syp_new' => 0]);

        $fine = StudentFine::withoutGlobalScope('branch')->firstOrFail();

        $this->assertSame(50000.0, (float) $fine->paid_amount);
        $this->assertSame(0.0, $fine->outstanding);
        // And the fee is credited what it is owed, not a rounding step more.
        $this->assertSame(700000.0, (float) $this->enrolment->fresh()->paid);

        // The clamp moves attribution, never money: the drawer holds the whole tender.
        $this->assertSame(750000.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);
        $this->assertSame('paid', $this->service()->dues([], 15)->items()[0]->payment_status);
    }

    /**
     * The other half of the clamp's contract: it must not be able to swallow a real
     * unpaid remainder. Here the shortfall is the student's, not the rounding's.
     */
    public function test_a_short_tender_leaves_the_fine_open_rather_than_clamping_it_shut(): void
    {
        $this->enrolment->update(['total_price' => 700000]);

        // Fee settled first, so there is no surplus on the fee side to draw on.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 700000, 'paid_usd' => 0]);
        $this->levy(50000);

        // $3.33 against a 50,000 fine is 49,950 — 50 short, and genuinely short.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 3.33, 'paid_syp_new' => 0]);

        $fine = StudentFine::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(49950.0, (float) $fine->paid_amount);
        $this->assertSame(700000.0, (float) $this->enrolment->fresh()->paid);

        // And the 50 is still owed, still payable, and settles the fine when paid.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 50, 'paid_usd' => 0]);

        $this->assertSame(50000.0, (float) $fine->fresh()->paid_amount);
    }

    public function test_the_dues_list_counts_unsettled_fines_as_outstanding(): void
    {
        $this->levy();

        $row = $this->service()->dues([], 15)->items()[0];

        $this->assertSame(7125000.0, (float) $row->total_charged);
        $this->assertSame(0.0, (float) $row->paid_total);
        $this->assertSame(7125000.0, (float) $row->remaining_amount);
        $this->assertSame('unpaid', $row->payment_status);
    }

    /**
     * The status filter runs in SQL and the label is computed in PHP. If the two drift,
     * the list serves rows whose own body contradicts the filter that selected them.
     */
    public function test_a_fully_paid_course_with_an_open_fine_is_not_listed_as_paid(): void
    {
        // Order matters: cash is allocated to fines FIRST, so a fee paid before the fine
        // is levied is the only way to reach "course settled, fine outstanding". Levying
        // first and then paying the fee amount would silently settle the fine instead,
        // and this test would pass while proving nothing.
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 6750000, 'paid_usd' => 0]);

        $this->levy();

        $row = $this->service()->dues([], 15)->items()[0];
        $this->assertSame(375000.0, (float) $row->remaining_amount);
        $this->assertSame('partial', $row->payment_status);

        // SQL agrees with the label at every arm.
        $this->assertCount(0, $this->service()->dues(['status' => 'paid'], 15)->items());
        $this->assertCount(1, $this->service()->dues(['status' => 'partial'], 15)->items());
        $this->assertCount(0, $this->service()->dues(['status' => 'unpaid'], 15)->items());
    }

    public function test_settling_the_fine_moves_the_row_to_paid(): void
    {
        $this->levy();

        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 7125000, 'paid_usd' => 0]);

        $this->assertCount(1, $this->service()->dues(['status' => 'paid'], 15)->items());
        $this->assertSame('paid', $this->service()->dues([], 15)->items()[0]->payment_status);
    }

    /**
     * A split tender's response describes the fee half only, and its receipt used to as
     * well: a student handing over 500,000 against a 375,000 fine was told, on the
     * document they were handed, that they had paid 125,000.
     */
    public function test_a_split_tender_names_its_other_voucher_and_the_receipt_totals_both(): void
    {
        $this->levy();

        $feeLog = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        $fineLog = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('category', TreasuryCategory::FINES->value)->where('amount', '>', 0)->firstOrFail();

        // Unchanged: the returned voucher is still the fee half, worth its own 125,000.
        $this->assertSame(125000.0, (float) $feeLog->amount);
        // The fee voucher is the PARENT, so the one the caller is handed heads the pair.
        $this->assertSame((int) $feeLog->id, (int) $fineLog->tender_parent_id);
        $this->assertSame([(int) $fineLog->id], $feeLog->relatedTenderIds());
        $this->assertSame([(int) $feeLog->id], $fineLog->relatedTenderIds());

        // Either leg may be presented at the counter, and both print the same tender.
        foreach ([$feeLog->id, $fineLog->id] as $id) {
            $receipt = $this->service()->receipt($id);

            $this->assertSame([(int) $feeLog->id, (int) $fineLog->id], $receipt['tender']['voucher_ids']);
            $this->assertSame(500000.0, $receipt['tender']['total_amount_syp_new']);
            $this->assertSame(500000.0, $receipt['tender']['paid_amount_syp_new']);
            $this->assertSame(0.0, $receipt['tender']['paid_amount_usd']);
            $this->assertSame([125000.0, 375000.0], array_column($receipt['tender']['lines'], 'amount_syp_new'));
            $this->assertSame(
                [TreasuryCategory::COURSE_FEES->value, TreasuryCategory::FINES->value],
                array_column($receipt['tender']['lines'], 'category')
            );
        }

        // Every pre-existing field keeps its old meaning: each leg still reports itself.
        $this->assertSame(125000.0, $this->service()->receipt($feeLog->id)['total_amount_syp_new']);
        $this->assertSame(375000.0, $this->service()->receipt($fineLog->id)['total_amount_syp_new']);
    }

    public function test_a_fine_free_payment_is_a_tender_of_one(): void
    {
        $log = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        $this->assertSame([], $log->relatedTenderIds());

        $receipt = $this->service()->receipt($log->id);

        $this->assertSame([(int) $log->id], $receipt['tender']['voucher_ids']);
        $this->assertSame(500000.0, $receipt['tender']['total_amount_syp_new']);
        $this->assertSame(500000.0, $receipt['total_amount_syp_new']);
        $this->assertCount(1, $receipt['tender']['lines']);
    }

    /**
     * THE reason the pairing is a stored column. Both tenders below share source_type,
     * source_id, branch, treasury, employee and the same second of created_at, so any
     * rule reading those alone puts all four vouchers on both receipts.
     */
    public function test_a_second_tender_does_not_join_the_first_ones_receipt(): void
    {
        $this->levy(100000, 'First');
        $first = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 200000, 'paid_usd' => 0]);

        $this->levy(50000, 'Second');
        $second = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 150000, 'paid_usd' => 0]);

        $this->assertSame(4, MainTreasuryLog::withoutGlobalScope('branch')->where('amount', '>', 0)->count());

        $firstReceipt = $this->service()->receipt($first->id);
        $secondReceipt = $this->service()->receipt($second->id);

        $this->assertCount(2, $firstReceipt['tender']['lines']);
        $this->assertCount(2, $secondReceipt['tender']['lines']);
        $this->assertSame(200000.0, $firstReceipt['tender']['total_amount_syp_new']);
        $this->assertSame(150000.0, $secondReceipt['tender']['total_amount_syp_new']);
        $this->assertSame([], array_intersect(
            $firstReceipt['tender']['voucher_ids'], $secondReceipt['tender']['voucher_ids']
        ));
    }

    public function test_the_statement_lists_the_levy_once_and_the_collection_once(): void
    {
        $this->levy();
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 500000, 'paid_usd' => 0]);

        $statement = $this->service()->statement($this->student->id);
        $rows = $statement['transactions'];

        // Opening fee, the levy, then the two collection vouchers.
        $this->assertSame(['initial_fee', 'fine', 'payment', 'payment'], array_column($rows, 'type'));
        $this->assertSame(-6750000.0, $rows[0]['amount_syp_new']);
        $this->assertSame(-375000.0, $rows[1]['amount_syp_new']);
        $this->assertSame(-7125000.0, $rows[1]['balance_syp_new']);

        // The running balance closes on the true outstanding figure, so the levy is not
        // double-counted against its own collection.
        $this->assertSame(-6625000.0, $rows[3]['balance_syp_new']);
        $this->assertSame(6625000.0, $statement['remaining_balance_syp_new']);
        $this->assertSame(7125000.0, $statement['total_fee_syp_new']);
        $this->assertSame(500000.0, $statement['total_paid_syp_new']);
    }

    /**
     * A lock-ORDER regression guard, the twin of the one in PaymentReversalTest.
     *
     * The canonical order across this role is enrolment -> fines -> treasury, and
     * recordPayment() is the reference implementation: it locks student_course, then
     * takes `SELECT ... FROM student_fines WHERE student_course_id = ? ... FOR UPDATE`,
     * and only then reaches main_treasuries inside record().
     *
     * adjust() used to run the other way round — record() first, so the treasury row was
     * X-locked and held to the OUTER commit (record() opens a nested transaction, which
     * is a savepoint, not a second transaction), and the student_fines INSERT happened
     * underneath it. Confirmed against the running MySQL rather than reasoned about:
     * session A holding recordPayment()'s FOR UPDATE range blocked session B's adjust()
     * insert to ERROR 1205 "Lock wait timeout exceeded". The server is REPEATABLE-READ,
     * so that range lock is a next-key GAP lock and the probe blocked even for a
     * student_course_id with no fines at all — the window is every payment for that
     * student, not only students who already have fines.
     *
     * WHAT THIS PROVES: adjust() touches student_fines BEFORE main_treasuries, so the
     * two paths acquire in the same order and cannot form a cycle. WHAT IT DOES NOT
     * PROVE: that no deadlock occurs — a real one needs two concurrent connections and
     * this suite is single-process. The assertion guards the one invariant that
     * prevents it.
     *
     * Matches inserts as well as selects, because on the fines side the lock is taken by
     * the INSERT and `from student_fines` never appears at all.
     */
    public function test_a_fine_levy_takes_its_locks_in_the_same_order_a_payment_does(): void
    {
        $tables = ['student_course', 'student_fines', 'main_treasuries'];
        $touched = [];

        DB::listen(function ($query) use (&$touched, $tables) {
            foreach ($tables as $table) {
                // First touch only: the lock is taken on the first statement against the
                // table and held to commit, so later statements say nothing about order.
                if (! isset($touched[$table])
                    && preg_match('/\b(from|into|update)\s+[`"]'.$table.'[`"]/i', $query->sql)) {
                    $touched[$table] = $query->sql;
                }
            }
        });

        $this->levy();

        $this->assertSame($tables, array_keys($touched),
            'adjust() must take its row locks in the canonical order (enrolment -> fines '
            .'-> treasury), or it deadlocks against recordPayment() for the same student.');
    }

    /**
     * The mechanics the fix relies on: the fine is written first with a null
     * treasury_log_id and stamped once the levy voucher exists, so the finished row is
     * indistinguishable from the one the old treasury-first order produced.
     */
    public function test_the_levy_still_ends_up_pointing_at_its_voucher(): void
    {
        $this->levy();

        $fine = StudentFine::withoutGlobalScope('branch')->firstOrFail();
        $log = MainTreasuryLog::withoutGlobalScope('branch')->latest('id')->firstOrFail();

        $this->assertSame((int) $log->id, (int) $fine->treasury_log_id);
        $this->assertSame($this->enrolment->id, (int) $log->source_id);
    }
}
