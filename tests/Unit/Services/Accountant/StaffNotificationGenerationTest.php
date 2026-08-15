<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\InventoryAdjustmentType;
use App\Enums\StaffNotificationType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\InventoryAdjustment;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\StaffNotification;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\InventoryMovementService;
use App\Services\Accountant\InventoryService;
use App\Services\Accountant\StaffNotifier;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * Where staff notifications come from (spec §2.4). The feed's read side is exercised over
 * HTTP in StaffFeedEndpointsTest; this file is about the two conditions that write a row,
 * because a feed nobody generates into is an empty screen that looks like it works.
 *
 * Spec §6 names the two cases this file exists for:
 *
 *   case 6 — **`low_stock` fires on the crossing, not on the state.** A shelf that is
 *   already low is moved by every claim and every write-off, so a condition of
 *   `quantity <= min_quantity` alone emits one notification per movement and buries the
 *   feed under the item the accountant has already been told about.
 *
 *   case 7 — **a rolled-back movement writes no notification.** The row is written from a
 *   DB::afterCommit callback registered inside apply(), so the movement and the line about
 *   it land together or not at all. Under RefreshDatabase this really is observable:
 *   Laravel swaps in a DatabaseTransactionsManager that discounts the suite's own outer
 *   transaction, so a callback registered inside a nested DB::transaction() fires on that
 *   closure's commit and is dropped on its rollback.
 *
 * The services are built by hand rather than resolved, in the style of
 * DeliverableClaimGateTest: what is asserted here is what the generation decides, and the
 * HTTP wiring is asserted where it lives.
 */
class StaffNotificationGenerationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $damascus;

    private Branch $homs;

    private Employee $employee;

    private InventoryItem $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->homs = Branch::factory()->create(['name' => 'Homs']);
        $this->employee = Employee::factory()->create(['branch_id' => $this->damascus->id]);

        $this->book = InventoryItem::create([
            'code' => 'MN-BK-101',
            'title' => 'Headway Elementary',
            'category' => 'كتب دراسية',
            'unit_cost_usd' => 6.5,
            'unit_price_usd' => 9,
        ]);
    }

    private function movements(): InventoryMovementService
    {
        return new InventoryMovementService;
    }

    private function stock(int $quantity, int $minQuantity, ?Branch $branch = null): InventoryStock
    {
        return InventoryStock::create([
            'inventory_item_id' => $this->book->id,
            'branch_id' => ($branch ?? $this->damascus)->id,
            'quantity' => $quantity,
            'min_quantity' => $minQuantity,
        ]);
    }

    /** Every movement in this file goes through a real transaction, as apply() demands. */
    private function move(int $delta, ?Branch $branch = null): void
    {
        DB::transaction(fn () => $this->movements()->apply(
            $this->book->id,
            ($branch ?? $this->damascus)->id,
            $delta,
            InventoryAdjustmentType::CORRECTION,
            $this->employee->id,
        ));
    }

    /** @return Collection<int, StaffNotification> */
    private function feed(?StaffNotificationType $type = null)
    {
        return StaffNotification::query()
            ->when($type, fn ($query) => $query->where('type', $type->value))
            ->orderBy('id')
            ->get();
    }

    // ---- low_stock ---------------------------------------------------------------------

    public function test_a_movement_that_crosses_the_minimum_writes_one_notification(): void
    {
        $this->stock(10, 5);

        $this->move(-6);   // 10 -> 4, and 4 is below the minimum of 5

        $feed = $this->feed();

        $this->assertCount(1, $feed);
        $this->assertSame(StaffNotificationType::LOW_STOCK, $feed[0]->type);
        $this->assertSame($this->damascus->id, (int) $feed[0]->branch_id);
        $this->assertSame('InventoryItems', $feed[0]->entity_name);
        $this->assertSame((string) $this->book->id, $feed[0]->entity_id);
        $this->assertNull($feed[0]->read_at, 'a generated notification starts unread');
        // The item is named rather than numbered, and both figures the accountant needs
        // to act are in the line.
        $this->assertStringContainsString('Headway Elementary', $feed[0]->title);
        $this->assertStringContainsString('4', $feed[0]->message);
        $this->assertStringContainsString('5', $feed[0]->message);
    }

    /**
     * **Spec §6 case 6.** The one that decides whether this feature is usable.
     */
    public function test_a_second_movement_while_the_shelf_is_already_low_writes_nothing(): void
    {
        $this->stock(10, 5);

        $this->move(-6);   // 10 -> 4: the crossing
        $this->move(-1);   // 4 -> 3: still low, but it crossed nothing
        $this->move(-1);   // 3 -> 2: likewise
        $this->move(-2);   // 2 -> 0: emptied, and still not a crossing

        $this->assertCount(1, $this->feed(),
            'the notification fired on the state rather than on the crossing: a shelf that is '
            .'already low emits one line per movement and buries the feed');
    }

    public function test_a_movement_that_leaves_the_shelf_above_its_minimum_writes_nothing(): void
    {
        $this->stock(10, 5);

        $this->move(-2);   // 10 -> 8
        $this->move(-2);   // 8 -> 6

        $this->assertCount(0, $this->feed());
    }

    /** At or below, not below: the minimum is the level at which a shelf counts as low. */
    public function test_landing_exactly_on_the_minimum_is_a_crossing(): void
    {
        $this->stock(10, 5);

        $this->move(-5);   // 10 -> 5

        $this->assertCount(1, $this->feed());
    }

    /**
     * The edge re-arms. A shelf restocked above its minimum and run down again is a second
     * event, and the accountant needs telling a second time.
     */
    public function test_a_shelf_restocked_and_run_down_again_notifies_a_second_time(): void
    {
        $this->stock(10, 5);

        $this->move(-6);    // 10 -> 4: crossing
        $this->move(+10);   // 4 -> 14: back above
        $this->move(-11);   // 14 -> 3: crossing again

        $this->assertCount(2, $this->feed());
    }

    /**
     * A shelf whose minimum is 0 is low when it is empty — the literal reading of spec
     * §2.4, and the one that matters, because `min_quantity` defaults to 0 and most rows
     * in this schema never get one set.
     */
    public function test_a_shelf_with_no_minimum_notifies_when_it_empties(): void
    {
        $this->stock(3, 0);

        $this->move(-3);   // 3 -> 0

        $this->assertCount(1, $this->feed());

        // And a movement that puts nothing back is not a second crossing.
        $this->move(+0);

        $this->assertCount(1, $this->feed());
    }

    /**
     * **Spec §6 case 7.** The notification is written from a DB::afterCommit callback
     * registered inside apply(), so a movement that never happened leaves no line claiming
     * a shelf moved.
     */
    public function test_a_rolled_back_movement_writes_no_notification(): void
    {
        $stock = $this->stock(10, 5);
        Cache::forget(StaffNotifier::VERSION_KEY);
        $version = (int) Cache::get(StaffNotifier::VERSION_KEY, 1);

        try {
            DB::transaction(function () {
                $this->movements()->apply(
                    $this->book->id, $this->damascus->id, -6,
                    InventoryAdjustmentType::CORRECTION, $this->employee->id,
                );

                // After the movement has really been written, so the rollback has
                // something to undo — a pre-flight refusal would prove nothing.
                throw new RuntimeException('the caller failed after the movement');
            });
            $this->fail('the transaction was expected to roll back');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(10, (int) $stock->fresh()->quantity, 'the movement itself did not roll back');
        $this->assertSame(0, InventoryAdjustment::count());
        $this->assertCount(0, $this->feed(),
            'a rolled-back movement left a notification about a shelf that never moved');

        // The half of this the database cannot undo for us, and therefore the half that
        // gives this test teeth. A notification written straight from apply() would ALSO
        // vanish on rollback — the row is inside the same transaction — so the row count
        // alone passes whether or not the write is deferred. The cache is not
        // transactional: if StaffNotifier ran at all, its bump survived, and the branch's
        // feed was invalidated over a shelf that never moved.
        $this->assertSame($version, (int) Cache::get(StaffNotifier::VERSION_KEY, 1),
            'the rolled-back movement still bumped the feed counter, so the notification was '
            .'written from inside the transaction rather than after it');
    }

    /** Each branch's own shelf, on its own feed. */
    public function test_the_notification_is_written_to_the_branch_whose_shelf_moved(): void
    {
        $this->stock(10, 5, $this->homs);

        $this->move(-6, $this->homs);

        $feed = $this->feed();

        $this->assertCount(1, $feed);
        $this->assertSame($this->homs->id, (int) $feed[0]->branch_id);
    }

    /**
     * The cached feed is bumped by the WRITER, not by a decorator: nothing on the
     * StaffFeedService pipeline is on this call path, so without this the branch would go
     * on being served the hour-old page that does not mention the shelf.
     */
    public function test_writing_a_notification_bumps_the_staff_feed_version(): void
    {
        $this->stock(10, 5);
        Cache::forget(StaffNotifier::VERSION_KEY);

        $before = (int) Cache::get(StaffNotifier::VERSION_KEY, 1);
        $this->move(-6);

        $this->assertGreaterThan($before, (int) Cache::get(StaffNotifier::VERSION_KEY, 1));
    }

    // ---- unpaid_student ----------------------------------------------------------------

    /**
     * The base services, not the container's Logged(Cached(...)) pipeline — the same
     * arrangement DeliverableClaimGateTest uses, and for the same reason.
     */
    private function inventory(): InventoryService
    {
        $rates = new ExchangeRateService;

        return new InventoryService(
            new InventoryMovementService,
            new StudentFinanceService(new TreasuryService($rates), $rates),
        );
    }

    private function student(float $totalPrice, float $paid): Student
    {
        $user = User::factory()->create([
            'first_name' => 'Rana', 'middle_name' => 'Samir', 'last_name' => 'Haddad',
        ]);
        $student = Student::factory()->create(['user_id' => $user->id, 'student_code' => 'STD-7788']);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->damascus->id])->id,
            'branch_id' => $this->damascus->id,
            'start_date' => now()->toDateString(),
            'total_price' => $totalPrice,
            'paid' => $paid,
        ]);

        return $student;
    }

    /** @param  array<string, mixed>  $overrides */
    private function claim(Student $student, array $overrides = []): void
    {
        $this->inventory()->claimDeliverable(
            $student->id,
            array_merge([
                'branchId' => $this->damascus->id,
                'itemId' => $this->book->id,
                'quantity' => 1,
            ], $overrides),
            $this->damascus->id,
            $this->employee->id,
        );
    }

    public function test_the_arrears_gate_writes_an_unpaid_student_notification(): void
    {
        $this->stock(10, 0);
        $student = $this->student(1000000, 400000);

        try {
            $this->claim($student);
            $this->fail('the claim was expected to be refused for arrears');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $feed = $this->feed();

        $this->assertCount(1, $feed);
        $this->assertSame(StaffNotificationType::UNPAID_STUDENT, $feed[0]->type);
        $this->assertSame($this->damascus->id, (int) $feed[0]->branch_id);
        $this->assertSame('Students', $feed[0]->entity_name);
        $this->assertSame((string) $student->id, $feed[0]->entity_id);
        // `users` has no name column; a null here is the documented gotcha this line
        // exists to rule out.
        $this->assertStringContainsString('Rana Samir Haddad', $feed[0]->message);
        $this->assertStringContainsString('STD-7788', $feed[0]->message);
        $this->assertStringContainsString('600,000.00', $feed[0]->message);
    }

    /** The refusal is the event, and it must survive the exception that carries it out. */
    public function test_the_notification_outlives_the_refusal_that_caused_it(): void
    {
        $this->stock(10, 0);
        $student = $this->student(1000000, 400000);

        try {
            $this->claim($student);
        } catch (AccountantApiException) {
            // Expected.
        }

        // Read back through a fresh query rather than a retained model: the write happens
        // on a path that then throws, which is exactly where an unflushed insert hides.
        $this->assertSame(1, StaffNotification::where('type', StaffNotificationType::UNPAID_STUDENT->value)->count());
    }

    public function test_a_claim_refused_for_a_foreign_branch_writes_nothing(): void
    {
        $this->stock(10, 0);
        $student = $this->student(1000000, 400000);   // in arrears, and still not the reason

        try {
            $this->claim($student, ['branchId' => $this->homs->id]);
            $this->fail('the claim was expected to be refused');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertCount(0, $this->feed(),
            'a foreign-branch refusal was reported as an unpaid student');
    }

    public function test_a_claim_for_an_unknown_student_writes_nothing(): void
    {
        $this->stock(10, 0);

        $this->expectException(ModelNotFoundException::class);

        try {
            $this->inventory()->claimDeliverable(
                999999,
                ['branchId' => $this->damascus->id, 'itemId' => $this->book->id, 'quantity' => 1],
                $this->damascus->id,
                $this->employee->id,
            );
        } finally {
            $this->assertCount(0, $this->feed());
        }
    }

    /** A student who owes nothing but asks for more than the shelf holds. */
    public function test_a_claim_past_the_end_of_the_shelf_writes_nothing(): void
    {
        $this->stock(2, 0);
        $student = $this->student(1000000, 1000000);

        try {
            $this->claim($student, ['quantity' => 5]);
            $this->fail('the claim was expected to be refused');
        } catch (ValidationException) {
            // Expected.
        }

        $this->assertCount(0, $this->feed(),
            'an empty shelf was reported as an unpaid student');
    }

    public function test_a_settled_student_claims_and_no_unpaid_notification_is_written(): void
    {
        $this->stock(10, 0);
        $student = $this->student(1000000, 1000000);

        $this->claim($student);

        $this->assertCount(0, $this->feed(StaffNotificationType::UNPAID_STUDENT));
    }

    /**
     * The two hooks composed: a legitimate claim that empties the shelf is not an unpaid
     * student, but it IS a low-stock crossing, and the movement inside the claim's own
     * transaction is what raises it.
     */
    public function test_a_claim_that_takes_the_shelf_below_its_minimum_raises_low_stock(): void
    {
        $this->stock(3, 2);
        $student = $this->student(1000000, 1000000);

        $this->claim($student, ['quantity' => 2]);   // 3 -> 1, below the minimum of 2

        $feed = $this->feed();

        $this->assertCount(1, $feed);
        $this->assertSame(StaffNotificationType::LOW_STOCK, $feed[0]->type);
    }
}
