<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\InventoryAdjustmentType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\InventoryServiceInterface;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentDeliverable;
use App\Models\StudentFine;
use App\Models\User;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\InventoryMovementService;
use App\Services\Accountant\InventoryService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Database\Seeders\InventoryItemSeeder;
use Database\Seeders\InventoryStockSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Endpoint 13 — handing an item to a student — and above all the gate in front of it.
 *
 * The case this file exists for is
 * test_a_student_owing_only_a_fine_is_blocked_and_nothing_is_written. Phase 1 shipped a
 * gate that read `total_price - paid`, which since fines became their own receivable is
 * the COURSE FEE ALONE, and a student whose fee was settled and whose fine was not walked
 * up to the counter and collected a certificate. Spec §2.9's answer is that the claim asks
 * StudentFinanceService for the balance rather than deriving one, and the fixture below is
 * built to catch a regression: a fully-paid enrolment plus one unpaid fine.
 *
 * Mostly against the service directly, in the style of AttendanceGateTest, so the
 * refusals are observed as the exceptions they are rather than through a status code.
 * Three cases go through HTTP instead, because what they assert only exists there: the
 * envelope and status of a successful claim, the rendered Arabic 403, and
 * `active_loans_count` on GET /inventory/branch/{id}, which is what spec §2.8 promises a
 * loan feeds.
 *
 * The fixture is the real seeder pair, so at Damascus MN-CR-101 (a certificate, not
 * returnable, priced) stands at 120, MN-BK-201 (a dictionary, returnable, and priced NULL
 * in the catalogue) at 6, and MN-BK-103 at 0.
 */
class DeliverableClaimGateTest extends TestCase
{
    use RefreshDatabase;

    private Branch $damascus;

    private Branch $homs;

    private User $user;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        // The lowest branch id becomes the main warehouse when the catalogue is seeded.
        Branch::factory()->create(['name' => 'Main warehouse']);
        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->homs = Branch::factory()->create(['name' => 'Homs']);

        $this->seed([InventoryItemSeeder::class, InventoryStockSeeder::class]);

        $this->user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->damascus->id,
        ]);

        $this->student = Student::factory()->create();

        // Settled in full by default. Every arrears case below moves this row or hangs a
        // fine off it, so "clear" is the starting point rather than a special case.
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->damascus->id])->id,
            'branch_id' => $this->damascus->id,
            'start_date' => now()->toDateString(),
            'total_price' => 1000000,
            'paid' => 1000000,
        ]);
    }

    /**
     * Called per test rather than in setUp, as InventoryEndpointsTest does: the fixture
     * above is written with BelongsToBranch inert, and one case below needs a caller who
     * is somebody else. Every other test authenticates, so the branch scope the arrears
     * gate reads student_course through is really applied.
     */
    private function actingAsAccountant(): void
    {
        Sanctum::actingAs($this->user);
    }

    /**
     * The base services, not the container's Logged(Cached(...)) pipeline: this file is
     * about what the gate decides, and the three HTTP cases exercise the wiring.
     */
    private function service(): InventoryService
    {
        $rates = new ExchangeRateService;

        return new InventoryService(
            new InventoryMovementService,
            new StudentFinanceService(new TreasuryService($rates), $rates),
        );
    }

    /**
     * A second, older enrolment for the same student, left owing.
     *
     * The gate must sum every live enrolment: a student part-way through their second
     * course while still owing on their first is exactly the case a "newest row only"
     * reading of the debt lets walk out with the goods.
     */
    private function olderUnpaidEnrolment(): StudentCourse
    {
        $older = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->damascus->id])->id,
            'branch_id' => $this->damascus->id,
            'start_date' => now()->subMonths(6)->toDateString(),
            'total_price' => 500000,
            'paid' => 200000,
        ]);

        // The debt has to sit on an OLDER row than the one a latest('id') lookup would
        // find, or the test passes against the very reading it exists to rule out. So the
        // student then starts a second course, settled in full, and that becomes current.
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->damascus->id])->id,
            'branch_id' => $this->damascus->id,
            'start_date' => now()->toDateString(),
            'total_price' => 800000,
            'paid' => 800000,
        ]);

        $this->assertGreaterThan($older->id, $this->enrolment->id);

        return $older;
    }

    public function test_a_debt_on_an_older_enrolment_still_blocks_the_claim(): void
    {
        $this->olderUnpaidEnrolment();

        $this->expectException(AccountantApiException::class);

        try {
            $this->claim();
        } finally {
            // Nothing left the building on the way to the refusal.
            $this->assertDatabaseCount('student_deliverables', 0);
            $this->assertDatabaseCount('inventory_adjustments', 0);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function claim(array $overrides = []): StudentDeliverable
    {
        $this->actingAsAccountant();

        return $this->service()->claimDeliverable(
            $this->student->id,
            array_merge([
                'itemId' => 'MN-CR-101',
                'branchId' => $this->damascus->id,
                'quantity' => 1,
            ], $overrides),
            $this->damascus->id,
            $this->employee->id,
        );
    }

    private function itemId(string $code): int
    {
        return InventoryItem::where('code', $code)->value('id');
    }

    private function stockAt(int $branchId, string $code): int
    {
        return (int) InventoryStock::where('branch_id', $branchId)
            ->where('inventory_item_id', $this->itemId($code))
            ->value('quantity');
    }

    /** Nothing moved, nothing recorded — asserted after every refusal. */
    private function assertNothingWasWritten(string $code = 'MN-CR-101', int $expected = 120): void
    {
        $this->assertSame($expected, $this->stockAt($this->damascus->id, $code));
        $this->assertDatabaseCount('student_deliverables', 0);
        $this->assertDatabaseCount('inventory_adjustments', 0);
    }

    // ---- the happy path -------------------------------------------------------------

    public function test_a_settled_student_claims_and_the_shelf_falls_by_the_quantity(): void
    {
        $deliverable = $this->claim(['quantity' => 2]);

        $this->assertSame(118, $this->stockAt($this->damascus->id, 'MN-CR-101'));
        $this->assertSame(2, (int) $deliverable->quantity);
        // Frozen from the catalogue, so a later price edit cannot restate the handover.
        $this->assertSame(5.0, (float) $deliverable->unit_price_usd);
        $this->assertNotNull($deliverable->claimed_at);
        $this->assertSame($this->employee->id, $deliverable->delivered_by);

        // The ledger row this claim caused, and the link back to it (spec §2.3).
        $this->assertDatabaseCount('inventory_adjustments', 1);
        $this->assertDatabaseHas('inventory_adjustments', [
            'id' => $deliverable->inventory_adjustment_id,
            'inventory_item_id' => $this->itemId('MN-CR-101'),
            'branch_id' => $this->damascus->id,
            'type' => InventoryAdjustmentType::STUDENT_CLAIM->value,
            'quantity_change' => -2,
            'quantity_before' => 120,
            'quantity_after' => 118,
            'student_id' => $this->student->id,
            'performed_by' => $this->employee->id,
        ]);
    }

    public function test_a_fine_that_has_already_been_settled_does_not_block_a_claim(): void
    {
        // A fine that has been paid off is not a receivable and must not block anything.
        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->damascus->id,
            'student_course_id' => $this->enrolment->id,
            'amount' => 50000,
            'paid_amount' => 50000,
            'reason' => 'Late payment',
            'issued_by' => $this->employee->id,
        ]);

        $this->claim();

        $this->assertSame(119, $this->stockAt($this->damascus->id, 'MN-CR-101'));
    }

    // ---- THE gate (spec §2.9) -------------------------------------------------------

    public function test_a_student_owing_only_a_fine_is_blocked_and_nothing_is_written(): void
    {
        // The Phase 1 regression, exactly: the COURSE FEE is settled in full, and the only
        // debt is a fine. A gate computing total_price - paid sees 0 and opens.
        $this->assertSame(0.0, (float) $this->enrolment->total_price - (float) $this->enrolment->paid,
            'the fixture must have a fully-paid enrolment, or this proves nothing');

        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->damascus->id,
            'student_course_id' => $this->enrolment->id,
            'amount' => 50000,
            'paid_amount' => 0,
            'reason' => 'Lost textbook',
            'issued_by' => $this->employee->id,
        ]);

        try {
            $this->claim();
            $this->fail('a student whose only debt is a fine must not collect anything');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
            // Verbatim from the CDC — not paraphrased, not translated.
            $this->assertSame('الطالب محظور بسبب متأخرات مالية', $e->getMessage());
        }

        $this->assertNothingWasWritten();
    }

    public function test_a_student_owing_only_fees_is_blocked_and_nothing_is_written(): void
    {
        $this->enrolment->update(['paid' => 400000]);

        try {
            $this->claim();
            $this->fail('a student in arrears on the course fee must not collect anything');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame('الطالب محظور بسبب متأخرات مالية', $e->getMessage());
        }

        $this->assertNothingWasWritten();
    }

    public function test_a_part_paid_fine_still_blocks_on_what_is_left_of_it(): void
    {
        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->damascus->id,
            'student_course_id' => $this->enrolment->id,
            'amount' => 50000,
            'paid_amount' => 49999,
            'reason' => 'Lost textbook',
            'issued_by' => $this->employee->id,
        ]);

        $this->expectException(AccountantApiException::class);

        try {
            $this->claim();
        } finally {
            $this->assertNothingWasWritten();
        }
    }

    public function test_the_arrears_refusal_is_answered_over_http_in_the_phase_one_envelope(): void
    {
        // Through the container, so this also proves the binding autowires
        // StudentFinanceServiceInterface into InventoryService and that
        // AccountantApiException renders rather than becoming a 500.
        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->damascus->id,
            'student_course_id' => $this->enrolment->id,
            'amount' => 50000,
            'paid_amount' => 0,
            'reason' => 'Lost textbook',
            'issued_by' => $this->employee->id,
        ]);

        $this->actingAsAccountant();

        $this->postJson("/api/accountant/students/{$this->student->id}/deliverables/claim", [
            'itemId' => 'MN-CR-101',
            'branchId' => $this->damascus->id,
            'quantity' => 1,
        ])
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'الطالب محظور بسبب متأخرات مالية');

        $this->assertNothingWasWritten();
    }

    // ---- the other refusals ---------------------------------------------------------

    public function test_a_foreign_branch_is_refused_and_writes_nothing(): void
    {
        $this->actingAsAccountant();

        try {
            // The caller sits at Damascus; the body names Homs.
            $this->service()->claimDeliverable(
                $this->student->id,
                ['itemId' => 'MN-CR-101', 'branchId' => $this->homs->id, 'quantity' => 1],
                $this->damascus->id,
                $this->employee->id,
            );
            $this->fail('a claim against another branch\'s shelf must be refused');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(120, $this->stockAt($this->homs->id, 'MN-CR-101'));
        $this->assertNothingWasWritten();
    }

    public function test_a_claim_past_the_end_of_the_shelf_is_refused_and_writes_nothing(): void
    {
        // MN-BK-103 is seeded at 0 at every ordinary branch.
        $this->expectException(ValidationException::class);

        try {
            $this->claim(['itemId' => 'MN-BK-103']);
        } finally {
            $this->assertNothingWasWritten('MN-BK-103', 0);
        }
    }

    public function test_an_unknown_student_is_a_404_and_writes_nothing(): void
    {
        $this->actingAsAccountant();
        $this->expectException(ModelNotFoundException::class);

        try {
            $this->service()->claimDeliverable(
                999999,
                ['itemId' => 'MN-CR-101', 'branchId' => $this->damascus->id, 'quantity' => 1],
                $this->damascus->id,
                $this->employee->id,
            );
        } finally {
            $this->assertNothingWasWritten();
        }
    }

    public function test_an_unresolvable_item_is_a_422_and_writes_nothing(): void
    {
        $this->expectException(ValidationException::class);

        try {
            $this->claim(['itemId' => 'NOPE-999']);
        } finally {
            $this->assertNothingWasWritten();
        }
    }

    // ---- loans (spec §2.8) ----------------------------------------------------------

    public function test_a_returnable_item_gets_a_due_date_and_a_null_catalogue_price_lands_as_zero(): void
    {
        // MN-BK-201 is the dictionary: returnable, and one of the two seeded items whose
        // unit_price_usd is NULL. student_deliverables.unit_price_usd is NOT NULL, so an
        // uncoalesced insert fails outright here.
        $this->assertNull(InventoryItem::where('code', 'MN-BK-201')->value('unit_price_usd'));

        $deliverable = $this->claim(['itemId' => 'MN-BK-201']);

        $this->assertNotNull($deliverable->due_back_at, 'a loan with no due date can never be chased');
        $this->assertTrue($deliverable->due_back_at->isFuture());
        $this->assertSame(0.0, (float) $deliverable->unit_price_usd);
        $this->assertSame(5, $this->stockAt($this->damascus->id, 'MN-BK-201'));
    }

    public function test_a_non_returnable_item_leaves_the_due_date_null_even_when_the_body_sends_one(): void
    {
        $deliverable = $this->claim([
            'itemId' => 'MN-CR-101',
            'dueBackAt' => now()->addMonths(2)->toDateString(),
        ]);

        // A certificate does not come back, so a due date on it would put it in
        // active_loans_count's company as a loan nobody can ever close.
        $this->assertNull($deliverable->due_back_at);
    }

    public function test_the_body_may_set_the_due_date_of_a_loan(): void
    {
        $due = now()->addDays(90)->startOfDay();

        $deliverable = $this->claim(['itemId' => 'MN-EQ-101', 'dueBackAt' => $due->toDateString()]);

        $this->assertSame($due->toDateString(), $deliverable->due_back_at->toDateString());
    }

    public function test_a_due_date_in_the_past_is_refused_and_writes_nothing(): void
    {
        $this->expectException(ValidationException::class);

        try {
            $this->claim(['itemId' => 'MN-EQ-101', 'dueBackAt' => now()->subDay()->toDateString()]);
        } finally {
            $this->assertNothingWasWritten('MN-EQ-101', 8);
        }
    }

    public function test_the_open_loan_shows_up_in_the_branch_stock_stats(): void
    {
        // Endpoint 2's active_loans_count is what spec §2.8 promises this feeds, and Task 3
        // already reads it — so this is the assertion that the claim writes what that count
        // is looking for, rather than a plausible row it never sees.
        $this->actingAsAccountant();

        $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.stats.active_loans_count', 0);

        // Through the CONTAINER, unlike every other case in this file, which builds the
        // base service by hand so refusals surface as exceptions. Since Task 8 the read
        // above is cached under inventory_branch_v{n}_{branchId}, and only the Cached
        // decorator bumps the version — a claim made on the bare service would leave the
        // second read serving the first one's payload, and this case would quietly assert
        // nothing at all. Resolving the interface runs the same Logged(Cached(Base))
        // pipeline the endpoint runs, so what is asserted below is the real round trip.
        $inventory = app(InventoryServiceInterface::class);
        $claim = fn (string $item) => $inventory->claimDeliverable(
            $this->student->id,
            ['itemId' => $item, 'branchId' => $this->damascus->id, 'quantity' => 1],
            $this->damascus->id,
            $this->employee->id,
        );

        $claim('MN-BK-201');   // returnable
        $claim('MN-CR-101');   // not returnable

        $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")
            ->assertStatus(200)
            // One, not two: a certificate is handed over, not lent.
            ->assertJsonPath('data.stats.active_loans_count', 1);

        // And it closes when the copy comes back. This one is a raw model write with no
        // service behind it, so nothing bumps the version — the cache is cleared by hand
        // rather than by pretending a decorator saw it.
        StudentDeliverable::whereNotNull('due_back_at')->update(['returned_at' => now()]);
        Cache::flush();

        $this->getJson("/api/accountant/inventory/branch/{$this->damascus->id}")
            ->assertJsonPath('data.stats.active_loans_count', 0);
    }

    // ---- the HTTP surface -----------------------------------------------------------

    public function test_the_endpoint_answers_201_with_the_claim_and_the_remaining_stock(): void
    {
        $this->actingAsAccountant();

        $this->postJson("/api/accountant/students/{$this->student->id}/deliverables/claim", [
            'itemId' => 'MN-CR-101',
            'branchId' => $this->damascus->id,
            'quantity' => 3,
        ])
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.student_id', $this->student->id)
            ->assertJsonPath('data.item_code', 'MN-CR-101')
            ->assertJsonPath('data.quantity', 3)
            ->assertJsonPath('data.is_returnable', false)
            ->assertJsonPath('data.due_back_at', null)
            // The contract's remainingStock, read off the ledger row written with it.
            ->assertJsonPath('data.remaining_stock', 117);

        $this->assertSame(117, $this->stockAt($this->damascus->id, 'MN-CR-101'));
        $this->assertDatabaseCount('student_deliverables', 1);
    }

    public function test_the_endpoint_refuses_an_unauthenticated_caller(): void
    {
        // No actingAsAccountant(): the accountant group sits behind auth:sanctum.
        $this->postJson("/api/accountant/students/{$this->student->id}/deliverables/claim", [
            'itemId' => 'MN-CR-101',
            'branchId' => $this->damascus->id,
        ])->assertStatus(401);

        $this->assertDatabaseCount('student_deliverables', 0);
    }

    public function test_the_endpoint_refuses_a_caller_with_no_employee_record(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/accountant/students/{$this->student->id}/deliverables/claim", [
            'itemId' => 'MN-CR-101',
            'branchId' => $this->damascus->id,
        ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');

        $this->assertNothingWasWritten();
    }
}
