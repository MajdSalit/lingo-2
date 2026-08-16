<?php

namespace Tests\Unit\Services\Accountant;

use App\Decorators\Accountant\InventoryService\CachedInventoryService;
use App\Decorators\Accountant\ShipmentService\CachedShipmentService;
use App\Interfaces\Accountant\InventoryServiceInterface;
use App\Interfaces\Accountant\ShipmentServiceInterface;
use App\Models\Shipment;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The inventory subsystem's cache layer: CachedInventoryService and CachedShipmentService
 * share one version counter, so they are tested as one thing.
 *
 * Nearly every case is driven off REFLECTION over the two interfaces rather than written
 * out by hand. That is the point of the file. A hand-written case per method tests the
 * methods that exist today, and the failure this phase is actually guarding against is
 * the method somebody adds in six months that quietly forgets to bump — a write whose
 * effects stay invisible for the full hour of the TTL. Here a new interface method is
 * treated as a write and must prove it invalidates; a new READ has to be declared below,
 * and declaring it is a deliberate act with a reviewer attached.
 *
 * No RefreshDatabase: the inner service is a mock and nothing here touches a table. The
 * cache driver under phpunit.xml is `array`, so each test starts with an empty store.
 */
class InventoryCacheTest extends TestCase
{
    /**
     * Every method on each interface that only READS. Everything else must bump.
     *
     * @var array<class-string, array<int, string>>
     */
    private const READS = [
        // `operations` is Phase 4's dispensing log: branch-keyed, newest first, and a
        // read like the three before it (spec §4.1 fences mutations, not reads).
        InventoryServiceInterface::class => ['mainStock', 'branchStock', 'reconciliation', 'operations'],
        ShipmentServiceInterface::class => ['list'],
    ];

    /** @var array<class-string, class-string> */
    private const DECORATORS = [
        InventoryServiceInterface::class => CachedInventoryService::class,
        ShipmentServiceInterface::class => CachedShipmentService::class,
    ];

    /**
     * The one read with no branch to isolate: mainStock() takes no branch and resolves
     * the warehouse from `branches.is_main_warehouse`, so every caller in the institute
     * is asking the identical question. Spec §5.1 gives it a key with no branch in it for
     * that reason. Every OTHER read must appear in branchKeyedReads().
     */
    private const BRANCH_FREE_READS = [InventoryServiceInterface::class.'::mainStock'];

    // ---- reads ---------------------------------------------------------------------

    #[DataProvider('readMethods')]
    public function test_a_read_is_served_from_cache_on_the_second_call(string $interface, string $method): void
    {
        $inner = Mockery::mock($interface);
        $inner->shouldReceive($method)->once()->andReturn(self::stubReturn($interface, $method));

        $decorator = $this->decorate($interface, $inner);
        $args = self::argsFor($interface, $method);

        $decorator->{$method}(...$args);
        $decorator->{$method}(...$args);   // second call must not reach the inner service

        $this->addToAssertionCount(1);
    }

    /**
     * Phase 1 shipped a live cross-branch leak by leaving the branch out of a cache key,
     * and one accountant was served another branch's vouchers under Redis. The per-test
     * array driver hides this class of bug completely — nothing carries between tests —
     * so it needs asserting explicitly.
     */
    #[DataProvider('branchKeyedReads')]
    public function test_one_branch_is_never_served_another_branchs_cached_read(
        string $interface, string $method, array $branchA, array $branchB
    ): void {
        $inner = Mockery::mock($interface);
        $inner->shouldReceive($method)->twice()->andReturn(self::stubReturn($interface, $method));

        $decorator = $this->decorate($interface, $inner);

        $decorator->{$method}(...$branchA);
        $decorator->{$method}(...$branchB);   // same question, other branch => must miss

        $this->addToAssertionCount(1);
    }

    /**
     * Guards the guard: a read added later that takes a branch and gets no isolation case
     * would otherwise sail past the provider above, which is hand-written because the
     * branch reaches `list()` inside its filters array and reflection cannot see that.
     */
    public function test_every_branch_keyed_read_has_an_isolation_case(): void
    {
        $covered = collect(self::branchKeyedReads())
            ->map(fn (array $case) => $case[0].'::'.$case[1])
            ->sort()->values()->all();

        $expected = collect(self::READS)
            ->flatMap(fn (array $reads, string $interface) => collect($reads)
                ->map(fn (string $method) => $interface.'::'.$method))
            ->reject(fn (string $name) => in_array($name, self::BRANCH_FREE_READS, true))
            ->sort()->values()->all();

        $this->assertSame($expected, $covered,
            'a read that takes a branch has no cross-branch isolation case');
    }

    // ---- writes --------------------------------------------------------------------

    /**
     * The acceptance case for the whole subsystem counter, run over EVERY non-read method
     * on both interfaces.
     *
     * The primed read is always CachedInventoryService::branchStock(), including for the
     * shipment writes: one counter for the subsystem is the design (spec §5.1), so a
     * dispatch is required to orphan the branch shelf it just emptied — not merely the
     * shipping board it appears on.
     */
    #[DataProvider('writeMethods')]
    public function test_every_write_orphans_the_subsystem_cache(string $interface, string $method): void
    {
        $readInner = Mockery::mock(InventoryServiceInterface::class);
        $readInner->shouldReceive('branchStock')->twice()->andReturn(['stats' => [], 'items' => collect()]);
        $reader = new CachedInventoryService($readInner);
        $reader->branchStock(7);

        $writeInner = Mockery::mock($interface);
        $writeInner->shouldReceive($method)->once()->andReturn(self::stubReturn($interface, $method));
        $writer = $this->decorate($interface, $writeInner);

        $writer->{$method}(...self::argsFor($interface, $method));

        // increment() on a missing key lands on 1, which is exactly the read default, so
        // a bump written without the add() first is a silent no-op — the Phase 1 bug.
        // The counter starts absent in every test, so this asserts the FIRST write too.
        $this->assertGreaterThan(1, (int) Cache::get(CachedInventoryService::VERSION_KEY),
            "{$interface}::{$method}() did not bump ".CachedInventoryService::VERSION_KEY);

        $reader->branchStock(7);   // version moved => key missed => inner hit a second time

        $this->addToAssertionCount(1);
    }

    /**
     * Every write in this subsystem runs inside the base service's own transaction. A
     * bump published from inside it names a version the write has not committed to yet,
     * and a concurrent reader repopulates that key from pre-commit state and serves it
     * for the full hour. DB::afterCommit is what defers it — and drops it on rollback,
     * which matters most for the dispatch that exceeds available stock.
     */
    public function test_the_bump_waits_for_the_outer_transaction_to_commit(): void
    {
        $inner = Mockery::mock(ShipmentServiceInterface::class);
        $inner->shouldReceive('updateStatus')->once()->andReturn(new Shipment);
        $decorator = new CachedShipmentService($inner);

        $seenInsideTransaction = 'not-run';

        DB::transaction(function () use ($decorator, &$seenInsideTransaction) {
            $decorator->updateStatus(1, 'in_transit', 1, 1);
            $seenInsideTransaction = Cache::get(CachedInventoryService::VERSION_KEY);
        });

        $this->assertNull($seenInsideTransaction,
            'the bump must not fire while the outer transaction is still open');
        $this->assertGreaterThan(1, (int) Cache::get(CachedInventoryService::VERSION_KEY),
            'the bump must fire once the outer transaction commits');
    }

    /**
     * Both decorators must name the SAME counter. A second constant with the same value
     * would pass every test above and drift the first time one of them is renamed.
     */
    public function test_the_two_decorators_share_one_version_counter(): void
    {
        $inner = Mockery::mock(ShipmentServiceInterface::class);
        $inner->shouldReceive('create')->once()->andReturn(new Shipment);

        (new CachedShipmentService($inner))->create([], 1, 1);

        $this->assertSame('inventory_version', CachedInventoryService::VERSION_KEY);
        $this->assertGreaterThan(1, (int) Cache::get(CachedInventoryService::VERSION_KEY),
            'a shipment write did not move the inventory counter');
    }

    // ---- providers and plumbing ----------------------------------------------------

    /** @return array<string, array{0: class-string, 1: string}> */
    public static function readMethods(): array
    {
        $cases = [];

        foreach (self::READS as $interface => $reads) {
            foreach ($reads as $method) {
                $cases[class_basename($interface).'::'.$method] = [$interface, $method];
            }
        }

        return $cases;
    }

    /**
     * Everything on either interface that is NOT declared a read. Reflection, so a method
     * added later is in this provider the day it is written.
     *
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function writeMethods(): array
    {
        $cases = [];

        foreach (self::READS as $interface => $reads) {
            foreach ((new \ReflectionClass($interface))->getMethods() as $method) {
                if (in_array($method->getName(), $reads, true)) {
                    continue;
                }

                $cases[class_basename($interface).'::'.$method->getName()] = [$interface, $method->getName()];
            }
        }

        return $cases;
    }

    /**
     * Hand-written because the branch reaches `list()` inside a filters array, which
     * reflection cannot see. test_every_branch_keyed_read_has_an_isolation_case() above
     * makes sure this list stays complete.
     *
     * @return array<string, array{0: class-string, 1: string, 2: array<int, mixed>, 3: array<int, mixed>}>
     */
    public static function branchKeyedReads(): array
    {
        return [
            'InventoryServiceInterface::branchStock' => [
                InventoryServiceInterface::class, 'branchStock', [1], [2],
            ],
            'InventoryServiceInterface::reconciliation' => [
                InventoryServiceInterface::class, 'reconciliation', [1], [2],
            ],
            'InventoryServiceInterface::operations' => [
                InventoryServiceInterface::class, 'operations', [1, [], 15], [2, [], 15],
            ],
            'ShipmentServiceInterface::list' => [
                ShipmentServiceInterface::class, 'list',
                [['branchId' => 1, 'status' => 'pending'], 15],
                [['branchId' => 2, 'status' => 'pending'], 15],
            ],
        ];
    }

    private function decorate(string $interface, mixed $inner): mixed
    {
        $decorator = self::DECORATORS[$interface];

        return new $decorator($inner);
    }

    /**
     * Arguments good enough to reach the decorator body, built from the signature. The
     * inner service is a mock, so the values only have to type-check and to differ
     * between branches where a test cares.
     *
     * @return array<int, mixed>
     */
    private static function argsFor(string $interface, string $method): array
    {
        $args = [];

        foreach ((new \ReflectionMethod($interface, $method))->getParameters() as $i => $parameter) {
            $type = $parameter->getType();

            $args[] = match ($type instanceof \ReflectionNamedType ? $type->getName() : null) {
                'int' => $i + 1,
                'string' => 'pending',
                'array' => [],
                'float' => 1.0,
                'bool' => true,
                default => null,
            };
        }

        return $args;
    }

    /**
     * A return value satisfying the decorator's own declared return type — PHP enforces
     * it on the way back out, so `null` would fatal rather than fail.
     */
    private static function stubReturn(string $interface, string $method): mixed
    {
        $type = (new \ReflectionMethod($interface, $method))->getReturnType();
        $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;

        return match ($name) {
            'int' => 0,
            'float' => 0.0,
            'bool' => true,
            'string' => '',
            // Both stock reads answer ['stats' => [], 'items' => Collection].
            'array' => ['stats' => [], 'items' => collect()],
            LengthAwarePaginator::class => new LengthAwarePaginator([], 0, 15, 1),
            Collection::class => collect(),
            // Eloquent models new up without touching the database.
            default => new $name,
        };
    }
}
