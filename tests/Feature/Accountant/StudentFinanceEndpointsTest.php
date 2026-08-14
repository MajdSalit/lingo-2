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
}
