<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentFinanceEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Course $course;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $this->branch->id,
        ]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->course = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->student = Student::factory()->create();
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);

        Sanctum::actingAs($user);
    }

    public function test_the_dues_list_shows_the_full_fee_outstanding(): void
    {
        $this->getJson('/api/accountant/financials/students')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.0.remaining_amount_syp_new', 6750000)
            ->assertJsonPath('data.0.payment_status', 'unpaid')
            ->assertJsonPath('data.0.total_fee_syp_new', 6750000)
            ->assertJsonPath('pagination.total_items', 1);
    }

    public function test_a_student_is_registered_with_an_opening_payment(): void
    {
        $response = $this->postJson('/api/accountant/students', [
            'first_name' => 'Lina', 'last_name' => 'Haddad',
            'email' => 'lina.haddad@example.com',
            'phone_number' => '0999123456',
            'course_id' => $this->course->id,
            'total_fee_syp_new' => 6750000,
            'initial_payment_syp_new' => 1000000,
        ])->assertStatus(201)->assertJsonPath('status', true);

        $this->assertDatabaseHas('students', ['id' => $response->json('data.id')]);
        $this->assertDatabaseHas('users', ['first_name' => 'Lina', 'last_name' => 'Haddad']);
        // The opening payment took the same path as any other: one treasury log, and the
        // enrolment credited by it.
        $this->assertDatabaseHas('student_course', [
            'course_id' => $this->course->id, 'total_price' => 6750000, 'paid' => 1000000,
        ]);
        $this->assertDatabaseHas('main_treasury_logs', [
            'source_type' => 'student_course', 'amount' => 1000000, 'category' => 'course_fees',
        ]);
    }

    /**
     * users.email is NOT NULL and UNIQUE and the repo owner ruled that every student
     * carries one, so registration without it is refused rather than stored as null.
     * This test exists to pin that decision: a later task relaxing the rule breaks here.
     * Note the frontend CDC for POST /students collects no email — a known contract
     * deviation the frontend has to be told about.
     */
    public function test_registering_a_student_without_an_email_is_refused(): void
    {
        $this->postJson('/api/accountant/students', [
            'first_name' => 'Lina', 'last_name' => 'Haddad',
            'phone_number' => '0999123456',
            'course_id' => $this->course->id,
            'total_fee_syp_new' => 6750000,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseMissing('users', ['first_name' => 'Lina', 'last_name' => 'Haddad']);
        // Middle name stays optional: the test above registered a student without one.
        $this->assertDatabaseCount('students', 1);
    }

    public function test_a_payment_moves_the_student_from_unpaid_to_partial(): void
    {
        // Read first, so the re-read below proves the write invalidated the cached page
        // rather than merely populating an empty cache.
        $this->getJson('/api/accountant/financials/students')
            ->assertJsonPath('data.0.payment_status', 'unpaid');

        $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 4500000,
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.payments_breakdown.syp_new', 4500000)
            ->assertJsonPath('data.total_amount_syp_new', 4500000);

        $this->getJson('/api/accountant/financials/students')
            ->assertOk()
            ->assertJsonPath('data.0.payment_status', 'partial')
            ->assertJsonPath('data.0.paid_amount_syp_new', 4500000)
            ->assertJsonPath('data.0.remaining_amount_syp_new', 2250000);
    }

    public function test_paying_more_than_is_owed_is_refused(): void
    {
        $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 9999999,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('main_treasury_logs', 0);
        $this->assertDatabaseHas('student_course', ['student_id' => $this->student->id, 'paid' => 0]);
    }

    public function test_a_hundred_dollar_note_without_a_serial_is_refused_at_this_branch(): void
    {
        $this->branch->update(['require_100_dollar_serial' => true]);

        $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_usd' => 100,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('banknotes');

        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_no_response_carries_a_syp_old_key(): void
    {
        $payment = $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 1000000,
        ])->assertStatus(201);

        $dues = $this->getJson('/api/accountant/financials/students')->assertOk();

        $this->assertDoesNotMatchRegularExpression('/syp_old/i', $payment->getContent());
        $this->assertDoesNotMatchRegularExpression('/syp_old/i', $dues->getContent());
    }

    private function makeEnrolment(float $paid): void
    {
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => $this->course->id,
            'branch_id' => $this->branch->id,
            'start_date' => now()->toDateString(),
            'paid' => $paid, 'total_price' => 6750000,
        ]);
    }

    /**
     * The status filter runs in SQL, before paginate(), so the pagination block counts
     * the rows the caller actually gets. Filtering the derived attribute after paginating
     * made total_items report the unfiltered set and served short pages.
     */
    public function test_the_status_filter_counts_only_the_rows_it_returns(): void
    {
        // setUp already left one unpaid enrolment; add two more, plus rows in the other
        // two states, so the unpaid set spans two pages at per_page=2 and the unfiltered
        // total (6) differs from the filtered one (3).
        $this->makeEnrolment(paid: 0);
        $this->makeEnrolment(paid: 0);
        $this->makeEnrolment(paid: 6750000);
        $this->makeEnrolment(paid: 6750000);
        $this->makeEnrolment(paid: 1000000);

        $response = $this->getJson('/api/accountant/financials/students?status=unpaid&per_page=2')
            ->assertOk()
            ->assertJsonPath('pagination.total_items', 3)
            ->assertJsonPath('pagination.total_pages', 2)
            ->assertJsonCount(2, 'data');

        foreach ($response->json('data') as $row) {
            $this->assertSame('unpaid', $row['payment_status']);
        }

        // The second page is full rather than empty — the whole point of the fix.
        $this->getJson('/api/accountant/financials/students?status=unpaid&per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payment_status', 'unpaid');

        // The other two states agree with the same SQL.
        $this->getJson('/api/accountant/financials/students?status=paid&per_page=15')
            ->assertOk()
            ->assertJsonPath('pagination.total_items', 2);
        $this->getJson('/api/accountant/financials/students?status=partial&per_page=15')
            ->assertOk()
            ->assertJsonPath('pagination.total_items', 1);
    }

    public function test_a_fine_raises_the_outstanding_total_on_the_dues_list(): void
    {
        // Read first, so the re-read below proves the fine invalidated the cached page
        // rather than merely populating an empty cache.
        $this->getJson('/api/accountant/financials/students')
            ->assertJsonPath('data.0.total_fee_syp_new', 6750000);

        $this->postJson("/api/accountant/financials/students/{$this->student->id}/adjustments", [
            'type' => 'fine', 'amount_syp_new' => 375000, 'reason' => 'Late book return',
        ])
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.amount_syp_new', 375000);

        $this->getJson('/api/accountant/financials/students')
            ->assertOk()
            ->assertJsonPath('data.0.total_fee_syp_new', 7125000)
            ->assertJsonPath('data.0.remaining_amount_syp_new', 7125000);

        $this->assertDatabaseHas('main_treasury_logs', [
            'category' => 'fines', 'source_type' => 'student_course', 'amount' => 0,
        ]);
    }

    /**
     * The request shape keeps a `discount` type for contract compatibility, but the
     * business rule is fine-only. The FormRequest refuses it before the service is
     * reached; the service repeats the check for callers that bypass the request.
     */
    public function test_a_discount_adjustment_is_refused(): void
    {
        $this->postJson("/api/accountant/financials/students/{$this->student->id}/adjustments", [
            'type' => 'discount', 'amount_syp_new' => 375000, 'reason' => 'Goodwill',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertDatabaseCount('main_treasury_logs', 0);
        $this->assertDatabaseHas('student_course', [
            'student_id' => $this->student->id, 'total_price' => 6750000,
        ]);
    }

    public function test_the_statement_opens_with_the_course_fee(): void
    {
        $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 4500000,
        ])->assertStatus(201);

        $this->getJson("/api/accountant/reports/students/{$this->student->id}/statement")
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.transactions.0.type', 'initial_fee')
            ->assertJsonPath('data.transactions.0.amount_syp_new', -6750000)
            ->assertJsonPath('data.transactions.1.type', 'payment')
            ->assertJsonPath('data.total_paid_syp_new', 4500000)
            ->assertJsonPath('data.remaining_balance_syp_new', 2250000);
    }

    /**
     * The 201 body still describes the fee voucher alone — that shape is a contract the
     * frontend is built against — but it now names the other leg, and the printed
     * receipt totals the money that actually crossed the counter.
     */
    public function test_a_split_payment_names_its_other_voucher_and_prints_the_whole_tender(): void
    {
        $this->postJson("/api/accountant/financials/students/{$this->student->id}/adjustments", [
            'type' => 'fine', 'amount_syp_new' => 375000, 'reason' => 'Late book return',
        ])->assertStatus(201);

        $payment = $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 500000,
        ])
            ->assertStatus(201)
            // Unchanged fields, to the value: this voucher is the fee half.
            ->assertJsonPath('data.total_amount_syp_new', 125000)
            ->assertJsonPath('data.category', 'course_fees')
            ->assertJsonCount(1, 'data.related_voucher_ids');

        $feeId = $payment->json('data.id');
        $fineId = $payment->json('data.related_voucher_ids.0');

        $this->assertIsInt($fineId);
        $this->assertNotSame($feeId, $fineId);

        // Printed from either leg, the receipt says 500,000.
        foreach ([$feeId, $fineId] as $id) {
            $this->getJson("/api/accountant/financials/receipts/{$id}/print")
                ->assertOk()
                ->assertJsonPath('data.receipt_number', $id)
                ->assertJsonPath('data.tender.total_amount_syp_new', 500000)
                ->assertJsonPath('data.tender.voucher_ids', [$feeId, $fineId])
                ->assertJsonCount(2, 'data.tender.lines');
        }

        // The fee leg still reports its own 125,000 under the old key.
        $this->getJson("/api/accountant/financials/receipts/{$feeId}/print")
            ->assertJsonPath('data.total_amount_syp_new', 125000);
    }

    public function test_printing_a_receipt_for_a_voucher_that_is_not_a_student_payment_is_refused(): void
    {
        $enrolment = StudentCourse::withoutGlobalScopes()->firstOrFail();

        $log = MainTreasuryLog::create([
            'branch_id' => $this->branch->id,
            'treasury_id' => MainTreasury::withoutGlobalScopes()->firstOrFail()->id,
            'employee_id' => $this->employee->id,
            'transaction_type' => 'expense',
            'amount' => 100000, 'paid_usd' => 0, 'paid_syp_new' => 100000,
            'description' => 'Monthly rent', 'category' => 'rent',
            // A numeric source_id under a source_type that is not an enrolment: the
            // combination Task 7 introduces, and the one that printed a wrong receipt.
            'source_type' => 'expense_claim', 'source_id' => $enrolment->id,
        ]);

        $this->getJson("/api/accountant/financials/receipts/{$log->id}/print")
            ->assertStatus(422)
            ->assertJsonValidationErrors('receipt');
    }

    public function test_a_receipt_prints_the_rate_that_was_applied(): void
    {
        $paymentId = $this->postJson("/api/accountant/financials/students/{$this->student->id}/payments", [
            'paid_syp_new' => 4500000,
        ])->assertStatus(201)->json('data.id');

        $this->getJson("/api/accountant/financials/receipts/{$paymentId}/print")
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.receipt_number', $paymentId)
            ->assertJsonPath('data.payment_breakdown_syp.exchange_rate_used', 15000)
            ->assertJsonPath('data.payment_breakdown_syp.syp_new_amount', 4500000)
            ->assertJsonPath('data.remaining_balance_syp_new', 2250000)
            ->assertJsonPath('data.receipt_url', "/receipts/{$paymentId}.pdf")
            ->assertJsonStructure(['data' => [
                'student_name', 'student_code', 'course_title', 'branch_name',
                'cashier_name', 'qr_code_data', 'receipt_url',
                'tender' => ['voucher_ids', 'total_amount_syp_new', 'lines'],
            ]])
            // A single-voucher payment is a tender of one, so the block is always there.
            ->assertJsonPath('data.tender.total_amount_syp_new', 4500000)
            ->assertJsonCount(1, 'data.tender.lines');
    }
}
