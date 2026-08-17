<?php

namespace Tests\Feature\Admin;

use App\Enums\RegistrationReceiptStatus;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\RegistrationReceipt;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Registration receipts, Admin side (spec §5.5, plan task 9).
 *
 * Most of this file is about ONE thing: the contract addresses the student and the course
 * by name, names are not unique, and booking a receipt against the wrong student is a
 * silent money error. Every refusal below asserts that nothing was written, not merely
 * that the status code was 422.
 */
class AdminReceiptEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private Course $course;

    private Student $maya;

    private StudentCourse $mayaEnrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->otherBranch = Branch::factory()->create();

        $this->user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->branch->id,
        ]);

        $this->course = Course::factory()->create([
            'branch_id' => $this->branch->id, 'course_name' => 'English B1',
        ]);

        $this->maya = $this->makeStudentNamed('Maya', 'Abo', 'Dehn');
        $this->mayaEnrolment = $this->enrol($this->maya, $this->course, $this->branch);

        // The row the list endpoint reads. Written directly so the read test does not
        // depend on the write test passing.
        RegistrationReceipt::create([
            'code' => 'REC-1001',
            'branch_id' => $this->branch->id,
            'student_course_id' => $this->mayaEnrolment->id,
            'total_amount_usd' => 150000,
            'required_now_usd' => 50000,
            'paid_amount_usd' => 100000,
            'next_due_date' => '2026-08-20',
            'status' => RegistrationReceiptStatus::PENDING,
            'notes' => 'Add notes for accountant...',
        ]);

        // Another branch's student, on another branch's course. Nothing this admin does
        // may reach either.
        $omar = $this->makeStudentNamed('Omar', null, 'Khalil');
        $spanish = Course::withoutGlobalScopes()->create([
            'course_name' => 'Spanish A1',
            'branch_id' => $this->otherBranch->id,
            'language_id' => $this->course->language_id,
            'level_id' => $this->course->level_id,
            'price_in_dollar' => 100000,
            'price_in_new_syp' => 100000,
            'session_count' => 28,
            'duration' => 120,
        ]);
        $this->enrol($omar, $spanish, $this->otherBranch);
    }

    // ---- reads ------------------------------------------------------------------

    public function test_index_lists_the_branchs_receipts_without_a_pagination_block(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/getRegistrationReceipts');

        $response->assertOk()
            ->assertJsonPath('message', 'Registration receipts retrieved successfully.')
            ->assertJsonPath('data.items.0.receiptId', 'REC-1001')
            ->assertJsonPath('data.items.0.currency', 'SYP');

        // The contract example is invalid JSON with the pagination block deleted; the
        // valid reading is `items` only (spec §8 item 7).
        $this->assertSame(['items'], array_keys($response->json('data')));
    }

    public function test_index_maps_the_column_names_the_contract_uses(): void
    {
        Sanctum::actingAs($this->user);

        $item = $this->getJson('/api/getRegistrationReceipts')->json('data.items.0');

        // Delta, not assertSame: the resource casts to float but JSON encodes a whole
        // float as `100000`, which json_decode hands back as an int, and assertSame is
        // strict about the type. The plan's assertSame(100000.0, ...) can never pass
        // through a JSON round-trip. The cent is the unit these figures mean.
        $this->assertEqualsWithDelta(100000.0, $item['receivedAmount'], 0.01);   // <- paid_amount_usd
        $this->assertEqualsWithDelta(150000.0, $item['totalDue'], 0.01);         // <- total_amount_usd
        $this->assertSame('2026-08-20', $item['dueDate']);      // <- next_due_date
        $this->assertSame('Pending', $item['status']);          // Title-cased from the enum
        $this->assertSame('Maya Abo Dehn', $item['studentName']);
        $this->assertSame('English B1', $item['course']);
    }

    public function test_index_does_not_show_another_branchs_receipts(): void
    {
        $otherEnrolment = StudentCourse::withoutGlobalScopes()
            ->where('branch_id', $this->otherBranch->id)->firstOrFail();

        RegistrationReceipt::create([
            'code' => 'REC-9999',
            'branch_id' => $this->otherBranch->id,
            'student_course_id' => $otherEnrolment->id,
            'total_amount_usd' => 120000,
            'required_now_usd' => 70000,
            'paid_amount_usd' => 50000,
            'next_due_date' => '2026-08-25',
            'status' => RegistrationReceiptStatus::PENDING,
        ]);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getRegistrationReceipts')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.receiptId', 'REC-1001');
    }

    // ---- the write --------------------------------------------------------------

    public function test_send_creates_a_pending_receipt_against_the_matched_enrolment(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
            'receivedAmount' => 100000, 'totalAmountDue' => 150000,
            'dueDate' => '2026-08-20', 'notes' => 'Add notes for accountant...',
        ])->assertOk()
            ->assertJsonPath('message', 'Registration receipt sent successfully.')
            ->assertJsonPath('data.status', 'Pending');

        $this->assertDatabaseHas('registration_receipts', [
            'student_course_id' => $this->mayaEnrolment->id,
            'branch_id' => $this->branch->id,
            // receivedAmount is what is still to be COLLECTED (owner ruling 2026-08-17),
            // so nothing is booked as paid until the accountant collects and writes the
            // treasury voucher for it.
            'required_now_usd' => 100000,
            'paid_amount_usd' => 0,
            'total_amount_usd' => 150000,
            'notes' => 'Add notes for accountant...',
        ]);
    }

    /**
     * `required_now_usd` is what the Accountant's collection strict-matches against, and
     * the owner ruled (2026-08-17) that the contract's `receivedAmount` is money still to
     * be COLLECTED. So the two are the same figure, and a receipt raised here is
     * collectable by the accountant without any further arithmetic.
     *
     * Booking it as already-paid instead was rejected: nothing on this endpoint writes a
     * treasury voucher, so the receipt would record cash the branch has no log for.
     */
    public function test_what_the_accountant_will_collect_is_the_amount_this_endpoint_was_given(): void
    {
        Sanctum::actingAs($this->user);

        $code = $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
            'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
        ])->assertOk()->json('data.receiptId');

        $receipt = RegistrationReceipt::where('code', $code)->firstOrFail();

        $this->assertSame('100000.00', (string) $receipt->required_now_usd);
        $this->assertSame('0.00', (string) $receipt->paid_amount_usd);
    }

    public function test_the_generated_code_is_unique_across_two_sends(): void
    {
        Sanctum::actingAs($this->user);

        $body = ['studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
            'receivedAmount' => 10, 'totalAmountDue' => 20, 'dueDate' => '2026-08-20'];

        $first = $this->postJson('/api/sendRegistrationReceipt', $body)->json('data.receiptId');
        $second = $this->postJson('/api/sendRegistrationReceipt', $body)->json('data.receiptId');

        $this->assertNotSame($first, $second);
        $this->assertStringStartsWith('REC-', (string) $first);
        // No placeholder ever escapes the transaction.
        $this->assertSame(0, RegistrationReceipt::where('code', 'like', 'REC-PENDING%')->count());
    }

    // ---- the guards -------------------------------------------------------------

    /** THE guard. Two students named the same: refuse, do not pick one. */
    public function test_an_ambiguous_student_name_is_refused_and_writes_nothing(): void
    {
        // Enrolled on English B1 too, at this same branch.
        $twin = $this->makeStudentNamed('Maya', 'Abo', 'Dehn');
        $this->enrol($twin, $this->course, $this->branch);

        $before = RegistrationReceipt::count();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
            'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
        ])->assertStatus(422)->assertJsonValidationErrors('studentName');

        $this->assertSame($before, RegistrationReceipt::count());
    }

    public function test_an_unmatched_student_name_is_refused(): void
    {
        $before = RegistrationReceipt::count();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Nobody At All', 'course' => 'English B1',
            'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
        ])->assertStatus(422);

        $this->assertSame($before, RegistrationReceipt::count());
    }

    public function test_an_unmatched_course_name_is_refused(): void
    {
        $before = RegistrationReceipt::count();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Maya Abo Dehn', 'course' => 'Klingon C3',
            'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
        ])->assertStatus(422);

        $this->assertSame($before, RegistrationReceipt::count());
    }

    /** A student at another branch is not "found" here, even by an exact name match. */
    public function test_a_student_from_another_branch_is_not_matched(): void
    {
        $before = RegistrationReceipt::count();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Omar Khalil', 'course' => 'Spanish A1',   // enrolled at otherBranch
            'receivedAmount' => 50000, 'totalAmountDue' => 120000, 'dueDate' => '2026-08-25',
        ])->assertStatus(422);

        $this->assertSame($before, RegistrationReceipt::count());
    }

    public function test_a_withdrawn_enrolment_is_not_matched(): void
    {
        $this->mayaEnrolment->update(['withdrawn_at' => now()]);

        $before = RegistrationReceipt::count();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [
            'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
            'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
        ])->assertStatus(422);

        $this->assertSame($before, RegistrationReceipt::count());
    }

    public function test_a_missing_body_is_refused_before_anything_is_matched(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/sendRegistrationReceipt', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['studentName', 'course', 'receivedAmount', 'totalAmountDue', 'dueDate']);
    }

    // ---- helpers ----------------------------------------------------------------

    private function makeStudentNamed(string $first, ?string $middle, string $last): Student
    {
        $user = User::factory()->create([
            // users.middle_name is NOT NULL, so "no middle name" is the empty string.
            // The matcher's array_filter drops it, which is what makes "Omar Khalil"
            // below an exact full-name match despite the missing part.
            'first_name' => $first, 'middle_name' => $middle ?? '', 'last_name' => $last,
        ]);

        return Student::factory()->create(['user_id' => $user->id]);
    }

    /** BelongsToBranch never sets branch_id on insert — it is written by hand here. */
    private function enrol(Student $student, Course $course, Branch $branch): StudentCourse
    {
        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'branch_id' => $branch->id,
            'start_date' => now()->toDateString(),
            'paid' => 0,
            'total_price' => 150000,
        ]);
    }
}
