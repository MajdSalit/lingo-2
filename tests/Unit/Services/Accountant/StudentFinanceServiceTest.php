<?php

namespace Tests\Unit\Services\Accountant;

use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\TreasuryClosure;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StudentFinanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        $this->course = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    public function test_a_payment_writes_one_treasury_log_and_moves_the_running_total(): void
    {
        $log = $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 4500000, 'paid_usd' => 0]
        );

        $this->assertSame('student_course', $log->source_type);
        $this->assertSame($this->enrolment->id, (int) $log->source_id);
        $this->assertSame(4500000.0, (float) $log->amount);

        // The ledger and the drawer moved together.
        $this->assertSame(4500000.0, (float) $this->enrolment->fresh()->paid);
        $this->assertDatabaseCount('main_treasury_logs', 1);
    }

    public function test_a_mixed_currency_payment_credits_the_syp_new_equivalent(): void
    {
        // branches.require_100_dollar_serial defaults to true, so a $100 note arrives
        // with its serial. This test is about the arithmetic; the serial rule itself is
        // covered by the two tests below.
        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 500000,
                'banknotes' => [['serial_number' => 'MB44219873A', 'denomination' => 100]]]
        );

        // 100 * 15000 + 500000
        $this->assertSame(2000000.0, (float) $this->enrolment->fresh()->paid);
    }

    public function test_paying_more_than_is_owed_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 9999999999, 'paid_usd' => 0]
        );
    }

    public function test_a_hundred_dollar_note_requires_a_serial_when_the_branch_demands_it(): void
    {
        $this->branch->update(['require_100_dollar_serial' => true]);

        $this->expectException(ValidationException::class);

        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0, 'banknotes' => []]
        );
    }

    public function test_a_serial_free_branch_accepts_the_same_payment(): void
    {
        $this->branch->update(['require_100_dollar_serial' => false]);

        $log = $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0, 'banknotes' => []]
        );

        $this->assertSame(1500000.0, (float) $log->amount);
    }

    public function test_the_dues_list_reports_remaining_and_status(): void
    {
        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 4500000, 'paid_usd' => 0]
        );

        $row = $this->service()->dues([], 15)->items()[0];

        $this->assertSame(2250000.0, (float) $row->remaining_amount);
        $this->assertSame('partial', $row->payment_status);
    }

    public function test_a_fully_paid_enrolment_reads_as_paid(): void
    {
        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 6750000, 'paid_usd' => 0]
        );

        $this->assertSame('paid', $this->service()->dues([], 15)->items()[0]->payment_status);
    }

    /**
     * A treasury that raises the exchange rate at the moment it books the voucher —
     * an administrator updating the rate between recordPayment()'s pre-flight read and
     * record()'s own read.
     */
    private function rateJumpingTreasury(TreasuryServiceInterface $inner): TreasuryServiceInterface
    {
        return new class($inner) implements TreasuryServiceInterface
        {
            public function __construct(private TreasuryServiceInterface $inner) {}

            public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog
            {
                ExchangeRate::create(['syp_new_rate' => 30000]);

                return $this->inner->record($branchId, $employeeId, $data);
            }

            public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
            {
                throw new \RuntimeException('Not used by this test.');
            }

            public function dailyStats(int $branchId, string $date): array
            {
                throw new \RuntimeException('Not used by this test.');
            }

            public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog
            {
                throw new \RuntimeException('Not used by this test.');
            }

            public function close(int $branchId, int $employeeId, array $data): TreasuryClosure
            {
                throw new \RuntimeException('Not used by this test.');
            }

            public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
            {
                throw new \RuntimeException('Not used by this test.');
            }

            public function verifyClosure(float $countedUsd, int $branchId): array
            {
                throw new \RuntimeException('Not used by this test.');
            }
        };
    }

    public function test_a_rate_rise_between_the_two_reads_cannot_overshoot_the_balance(): void
    {
        $rates = new ExchangeRateService;
        $service = new StudentFinanceService(
            $this->rateJumpingTreasury(new TreasuryService($rates)), $rates
        );

        // $300 at the pre-flight rate of 15,000 is 4,500,000 — inside the 6,750,000 owed,
        // so the gate before the transaction passes. record() books it at 30,000, i.e.
        // 9,000,000, which is not. Only a check on the BOOKED figure catches this.
        try {
            $service->recordPayment($this->student->id, $this->branch->id, $this->employee->id, [
                'paid_usd' => 300, 'paid_syp_new' => 0,
                'banknotes' => [['serial_number' => 'MB44219873A', 'denomination' => 100]],
            ]);
            $this->fail('A booked amount larger than the balance was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        // The log, the drawer movement and the credit rolled back together.
        $this->assertDatabaseCount('main_treasury_logs', 0);
        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
        $this->assertSame(0.0, (float) MainTreasury::withoutGlobalScopes()->first()->balance);
    }

    public function test_a_refused_opening_payment_rolls_the_whole_registration_back(): void
    {
        $this->branch->update(['require_100_dollar_serial' => true]);

        try {
            $this->service()->register($this->branch->id, $this->employee->id, [
                'first_name' => 'Rollback', 'last_name' => 'Case',
                'email' => 'rollback.case@example.com',
                'course_id' => $this->course->id,
                'total_fee_syp_new' => 6750000,
                // A $100 note handed over with no serial recorded.
                'initial_payment_usd' => 100,
            ]);
            $this->fail('A registration whose opening payment was refused still committed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('banknotes', $e->errors());
        }

        // No orphan user, student or enrolment survives — only the ones setUp made.
        $this->assertDatabaseMissing('users', ['email' => 'rollback.case@example.com']);
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('student_course', 1);
    }

    public function test_a_student_with_no_active_enrolment_cannot_take_a_payment(): void
    {
        $stranger = Student::factory()->create();

        try {
            $this->service()->recordPayment($stranger->id, $this->branch->id, $this->employee->id,
                ['paid_syp_new' => 100000, 'paid_usd' => 0]);
            $this->fail('A payment was taken for a student with no enrolment.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('student', $e->errors());
        }

        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_a_usd_payment_is_refused_when_no_rate_has_been_set(): void
    {
        ExchangeRate::query()->delete();

        try {
            $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id, [
                'paid_usd' => 100, 'paid_syp_new' => 0,
                'banknotes' => [['serial_number' => 'MB44219873A', 'denomination' => 100]],
            ]);
            $this->fail('A USD payment was booked with no exchange rate on file.');
        } catch (ValidationException $e) {
            // record()'s guard, propagated untouched. The pre-flight gate here cannot
            // catch it: currentRate() falls back to 1.0, so $100 reads as 100 SYP-new.
            $this->assertArrayHasKey('paid_usd', $e->errors());
        }

        $this->assertDatabaseCount('main_treasury_logs', 0);
        $this->assertSame(0.0, (float) $this->enrolment->fresh()->paid);
    }
}
