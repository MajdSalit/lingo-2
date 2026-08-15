<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\InventoryMovementService;
use App\Services\Accountant\InventoryService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Database\Seeders\InventoryItemSeeder;
use Database\Seeders\InventoryStockSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Spec §7 case 9: two accountants claim the last copy of a book at the same moment, and
 * exactly one of them gets it.
 *
 * Deliberately NOT using RefreshDatabase, which is why this is its own class. RefreshDatabase
 * wraps each test in a transaction that is never committed, so a second connection cannot
 * see the fixture at all — it would 404 on the student long before it reached the stock
 * row, and any "race" observed that way would be an artefact. The fixture here is really
 * committed, and the schema is rebuilt on both sides of the test so the shared MySQL
 * `testing` database is left exactly as it was found.
 *
 * MySQL only, and skipped rather than faked elsewhere: `lockForUpdate()` compiles to
 * nothing on SQLite, so there is no lock there to race for at all. That is precisely why
 * this file exists — the guard is invisible to CI's driver.
 *
 * How the race is made deterministic: two threads cannot be run from one PHP process, so
 * the first claim is left holding its transaction open and the second is given a one
 * second `innodb_lock_wait_timeout`. The second claimant then hits the real lock the first
 * one is holding and is thrown off it by MySQL (ERROR 1205) instead of blocking for the
 * server default of fifty seconds.
 *
 * WHAT THIS DOES AND DOES NOT PROVE. It proves that while one claim is in flight, a second
 * session cannot read the stock row it would decide from, and writes nothing — which is
 * what makes "exactly one succeeds" true. It does not run the two claims simultaneously,
 * so it cannot show the losing accountant's error message as a user would see it; with a
 * normal lock timeout the second claimant would wait, re-read 0 after the first committed,
 * and get the 422 from apply()'s below-zero guard instead. The assertion on the FAILING
 * STATEMENT is what stops this from being theatre: without lockForUpdate() the second
 * claimant still times out, but on its UPDATE, having already read a stale quantity and
 * decided from it — a lost update, and a passing test. Verified by mutation.
 */
class DeliverableClaimConcurrencyTest extends TestCase
{
    /** The second connection's name — the same database, a genuinely separate session. */
    private const SECOND = 'claim_race';

    private string $defaultConnection;

    private Branch $damascus;

    private Employee $employee;

    private Student $student;

    private InventoryItem $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->defaultConnection = DB::getDefaultConnection();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped(
                'lockForUpdate() is a no-op on SQLite, so there is no lock here to race for. '
                .'The guard is verified on MySQL only.'
            );
        }

        // A committed schema and a committed fixture: the second connection must be able
        // to see both. RefreshDatabase's own bookkeeping is told the database has been
        // migrated so a later test does not repeat the work.
        Artisan::call('migrate:fresh');
        RefreshDatabaseState::$migrated = true;

        Branch::factory()->create(['name' => 'Main warehouse']);
        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);

        $this->seed([InventoryItemSeeder::class, InventoryStockSeeder::class]);

        $this->employee = Employee::factory()->create([
            'user_id' => User::factory()->create()->id,
            'branch_id' => $this->damascus->id,
        ]);

        $this->student = Student::factory()->create();
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->damascus->id])->id,
            'branch_id' => $this->damascus->id,
            'start_date' => now()->toDateString(),
            'total_price' => 1000,
            'paid' => 1000,
        ]);

        // Exactly one copy left, so "the last unit" is literal.
        $this->book = InventoryItem::where('code', 'MN-BK-201')->firstOrFail();
        InventoryStock::where('inventory_item_id', $this->book->id)
            ->where('branch_id', $this->damascus->id)
            ->update(['quantity' => 1]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->defaultConnection);

        // Everything above was committed, so it has to be swept up by hand: the MySQL
        // `testing` schema is shared with the rest of the suite.
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::purge(self::SECOND);
            Artisan::call('migrate:fresh');
            RefreshDatabaseState::$migrated = true;
        }

        parent::tearDown();
    }

    private function service(): InventoryService
    {
        $rates = new ExchangeRateService;

        return new InventoryService(
            new InventoryMovementService,
            new StudentFinanceService(new TreasuryService($rates), $rates),
        );
    }

    private function claim(): void
    {
        $this->service()->claimDeliverable(
            $this->student->id,
            ['itemId' => $this->book->code, 'branchId' => $this->damascus->id, 'quantity' => 1],
            $this->damascus->id,
            $this->employee->id,
        );
    }

    public function test_two_claims_of_the_last_unit_leave_exactly_one_winner(): void
    {
        $first = DB::connection($this->defaultConnection);
        $first->beginTransaction();

        try {
            // Claim one: takes the row lock, drops the shelf to 0, does not commit.
            $this->claim();

            $this->assertSame(0, (int) InventoryStock::where('inventory_item_id', $this->book->id)
                ->where('branch_id', $this->damascus->id)->value('quantity'));

            // Claim two, on its own session. One second rather than the server's fifty, so
            // the test finishes; it is the same lock either way.
            config(['database.connections.'.self::SECOND => config('database.connections.'.$this->defaultConnection)]);
            DB::purge(self::SECOND);
            DB::connection(self::SECOND)->statement('SET SESSION innodb_lock_wait_timeout = 1');

            DB::setDefaultConnection(self::SECOND);

            $refused = null;

            try {
                $this->claim();
            } catch (\Throwable $e) {
                $refused = $e;
            } finally {
                DB::setDefaultConnection($this->defaultConnection);
            }

            $this->assertNotNull($refused,
                'the second claim read the stock row while the first still held it — '
                .'both accountants would hand over the same copy');

            // MySQL threw it off the lock rather than letting it read a stale quantity.
            $this->assertStringContainsString('lock wait timeout', strtolower($refused->getMessage()));

            // And it was thrown off the READ, not the write. This is the assertion that
            // makes the test worth having: drop lockForUpdate() from apply() and the second
            // claimant still times out — but on its UPDATE, having already read a stale 1
            // and decided the shelf could take another claim. That is the lost update this
            // guard exists to prevent, and only the failing statement distinguishes it.
            $this->assertInstanceOf(QueryException::class, $refused);
            $sql = strtolower($refused->getSql());
            $this->assertStringStartsWith('select', $sql, "the second claimant's blocking statement was: {$sql}");
            $this->assertStringContainsString('inventory_stocks', $sql);
            $this->assertStringContainsString('for update', $sql);

            $first->commit();
        } catch (\Throwable $e) {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }

            throw $e;
        }

        // One winner: one handover, one ledger row, and an empty shelf rather than −1.
        $this->assertSame(0, (int) InventoryStock::where('inventory_item_id', $this->book->id)
            ->where('branch_id', $this->damascus->id)->value('quantity'));
        $this->assertDatabaseCount('student_deliverables', 1);
        $this->assertDatabaseCount('inventory_adjustments', 1);
    }
}
