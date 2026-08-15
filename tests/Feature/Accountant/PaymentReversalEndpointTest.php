<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A reversal seen through the API, cache and all.
 *
 * CachedTreasuryService::reverse() bumped `treasury_version` only, so the Accountant's
 * student screens — dues(), statement(), receipt(), all keyed on
 * `student_finance_version` — kept serving pre-reversal figures for the full hour while
 * the treasury screens showed the reversal immediately.
 */
class PaymentReversalEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['require_100_dollar_serial' => false]);
        $user = User::factory()->create();
        $employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $this->branch->id,
        ]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);

        Sanctum::actingAs($user);
    }

    public function test_a_reversal_invalidates_the_cached_student_screens(): void
    {
        $paymentId = $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 4500000,
        ])->assertStatus(201)->json('data.id');

        // Read all three FIRST, so the re-reads below prove the reversal invalidated a
        // populated cache rather than merely filling an empty one.
        $this->getJson("/api/accountant/reports/students/{$this->student->id}/statement")
            ->assertJsonPath('data.remaining_balance_syp_new', 2250000);
        $this->getJson('/api/accountant/financials/students')
            ->assertJsonPath('data.0.payment_status', 'partial');
        $this->getJson("/api/accountant/financials/receipts/{$paymentId}/print")
            ->assertJsonPath('data.remaining_balance_syp_new', 2250000);

        $this->postJson("/api/accountant/treasury/transactions/{$paymentId}/reverse", [
            'reversal_reason' => 'Paid by the wrong student',
        ])->assertOk();

        $statement = $this->getJson("/api/accountant/reports/students/{$this->student->id}/statement")
            ->assertOk()
            ->assertJsonPath('data.remaining_balance_syp_new', 6750000)
            ->assertJsonPath('data.total_paid_syp_new', 0)
            ->json('data.transactions');

        $this->assertSame('reversal', end($statement)['type']);
        $this->assertSame(-4500000, end($statement)['amount_syp_new']);
        $this->assertSame(-6750000, end($statement)['balance_syp_new']);

        $this->getJson('/api/accountant/financials/students')
            ->assertOk()
            ->assertJsonPath('data.0.payment_status', 'unpaid')
            ->assertJsonPath('data.0.remaining_amount_syp_new', 6750000);

        $this->getJson("/api/accountant/financials/receipts/{$paymentId}/print")
            ->assertOk()
            ->assertJsonPath('data.remaining_balance_syp_new', 6750000);
    }
}
