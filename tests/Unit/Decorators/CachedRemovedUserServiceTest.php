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
    public function test_activate_busts_the_cached_pages(): void
    {
        Cache::put('removed_users_version', 3);

        $inner = Mockery::mock(RemovedUserServiceInterface::class);
        $inner->shouldReceive('activate')->once()->with(9)->andReturn(new User);

        (new CachedRemovedUserService($inner))->activate(9);

        $this->assertSame(4, Cache::get('removed_users_version'));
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
