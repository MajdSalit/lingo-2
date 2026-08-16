<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\RemovedUserService\CachedRemovedUserService;
use App\Interfaces\Admin\RemovedUserServiceInterface;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedRemovedUserServiceTest extends TestCase
{
    public function test_activate_busts_the_cached_pages_and_rewarms_the_current_one(): void
    {
        Cache::put('removed_users_version', 3);
        Cache::put('removed_users_v3_page_1_10', 'stale page');

        $fresh = new LengthAwarePaginator([], 0, 10);

        $inner = Mockery::mock(RemovedUserServiceInterface::class);
        $inner->shouldReceive('activate')->once()->with(9)->andReturn(new User);
        // activate() does not only bump the version: it write-through refreshes the page
        // the admin is on, so it re-reads that page from the inner service exactly once.
        $inner->shouldReceive('getAllRemovedUsersPaginated')->once()->with(10)->andReturn($fresh);

        $decorator = new CachedRemovedUserService($inner);
        $decorator->activate(9);

        $this->assertSame(4, Cache::get('removed_users_version'));
        // The old page is orphaned rather than deleted — the new version key is what a
        // subsequent read looks at, and activate() has already filled it.
        $this->assertSame($fresh, Cache::get('removed_users_v4_page_1_10'));
        $this->assertSame($fresh, $decorator->getAllRemovedUsersPaginated(10));
    }

    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(RemovedUserServiceInterface::class);
        $inner->shouldReceive('getAllRemovedUsersPaginated')->once()
            ->andReturn(new LengthAwarePaginator([], 0, 10));

        $decorator = new CachedRemovedUserService($inner);
        $decorator->getAllRemovedUsersPaginated(10);
        $decorator->getAllRemovedUsersPaginated(10);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }
}
