<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Accountant\TreasuryService\CachedTreasuryService;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasuryLog;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class CachedTreasuryServiceTest extends TestCase
{
    public function test_stats_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('dailyStats')->once()->andReturn([]);

        $decorator = new CachedTreasuryService($inner);
        $decorator->dailyStats(1, '2026-08-13');
        $decorator->dailyStats(1, '2026-08-13');

        $this->addToAssertionCount(1);
    }

    public function test_recording_orphans_the_cached_stats(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('dailyStats')->twice()->andReturn([]);
        $inner->shouldReceive('record')->once()->andReturn(new MainTreasuryLog);

        $decorator = new CachedTreasuryService($inner);
        $decorator->dailyStats(1, '2026-08-13');
        $decorator->record(1, 1, []);
        $decorator->dailyStats(1, '2026-08-13');   // version bumped => miss => inner hit again

        $this->addToAssertionCount(1);
    }

    /** increment() on a missing key lands on 1, which equals the read default. */
    public function test_the_very_first_write_still_invalidates(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('record')->once()->andReturn(new MainTreasuryLog);

        (new CachedTreasuryService($inner))->record(1, 1, []);

        $this->assertGreaterThan(1, (int) Cache::get('treasury_version'));
    }

    /**
     * Regression: the transactions/serials keys were built from filters and page only.
     * The underlying queries are branch-scoped, so two branches asking the same question
     * get different answers — sharing one entry served an accountant another branch's
     * vouchers. The per-test array cache driver hides this, hence an explicit test.
     */
    public function test_two_branches_do_not_share_a_cached_transactions_page(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('transactions')->twice()->andReturn($this->emptyPage());

        $decorator = new CachedTreasuryService($inner);
        $decorator->transactions(1, ['date' => '2026-08-13'], 15);
        $decorator->transactions(2, ['date' => '2026-08-13'], 15);   // same filters, other branch

        $this->addToAssertionCount(1);
    }

    public function test_two_branches_do_not_share_a_cached_serials_page(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('serials')->twice()->andReturn($this->emptyPage());

        $decorator = new CachedTreasuryService($inner);
        $decorator->serials(1, ['serial_number' => 'MB44'], 15);
        $decorator->serials(2, ['serial_number' => 'MB44'], 15);

        $this->addToAssertionCount(1);
    }

    private function emptyPage(): LengthAwarePaginator
    {
        return new LengthAwarePaginator([], 0, 15, 1);
    }

    /**
     * Task 5's recordPayment() wraps record() in its own DB::transaction. Bumping the
     * version inside it publishes a new key while the write is still uncommitted, so a
     * concurrent reader repopulates the cache from pre-commit state and serves it for
     * the full hour. The bump must wait for the outermost commit.
     */
    public function test_the_cache_bump_waits_for_the_outer_transaction_to_commit(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('record')->once()->andReturn(new MainTreasuryLog);
        $decorator = new CachedTreasuryService($inner);

        $seenInsideTransaction = 'not-run';
        DB::transaction(function () use ($decorator, &$seenInsideTransaction) {
            $decorator->record(1, 1, []);
            $seenInsideTransaction = Cache::get('treasury_version');
        });

        $this->assertNull($seenInsideTransaction, 'the bump must not fire while the outer transaction is still open');
        $this->assertGreaterThan(1, (int) Cache::get('treasury_version'), 'the bump must fire once the outer transaction commits');
    }

    public function test_different_filters_do_not_share_a_cache_entry(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('dailyStats')->twice()->andReturn([]);

        $decorator = new CachedTreasuryService($inner);
        $decorator->dailyStats(1, '2026-08-13');
        $decorator->dailyStats(2, '2026-08-13');

        $this->addToAssertionCount(1);
    }
}
