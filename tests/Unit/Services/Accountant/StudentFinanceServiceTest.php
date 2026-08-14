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
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StudentFinanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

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
        $course = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $course->id,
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
}
