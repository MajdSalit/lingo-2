<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Accountant\TreasuryService\CachedTreasuryService;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasuryLog;
use Illuminate\Support\Facades\Cache;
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
