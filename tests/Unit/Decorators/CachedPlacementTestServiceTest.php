<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\PlacementTestService\CachedPlacementTestService;
use App\Interfaces\Admin\PlacementTestServiceInterface;
use App\Models\PlacementTest;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedPlacementTestServiceTest extends TestCase
{
    public function test_delete_busts_the_cached_pages(): void
    {
        Cache::put('placement_tests_version', 4);

        $inner = Mockery::mock(PlacementTestServiceInterface::class);
        $inner->shouldReceive('delete')->once()->with(7)->andReturn(true);

        (new CachedPlacementTestService($inner))->delete(7);

        $this->assertSame(5, Cache::get('placement_tests_version'));
    }

    public function test_create_busts_the_cached_pages(): void
    {
        Cache::put('placement_tests_version', 1);

        $inner = Mockery::mock(PlacementTestServiceInterface::class);
        $inner->shouldReceive('create')->once()->andReturn(new PlacementTest);

        (new CachedPlacementTestService($inner))->create([], []);

        $this->assertSame(2, Cache::get('placement_tests_version'));
    }

    public function test_update_busts_the_cached_pages(): void
    {
        Cache::put('placement_tests_version', 1);

        $inner = Mockery::mock(PlacementTestServiceInterface::class);
        $inner->shouldReceive('update')->once()->andReturn(new PlacementTest);

        (new CachedPlacementTestService($inner))->update(3, [], []);

        $this->assertSame(2, Cache::get('placement_tests_version'));
    }

    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(PlacementTestServiceInterface::class);
        // ->once() is the whole point: it proves the cache is actually consulted
        $inner->shouldReceive('getAllPaginated')->once()->andReturn(new LengthAwarePaginator([], 0, 10));

        $decorator = new CachedPlacementTestService($inner);
        $decorator->getAllPaginated(10);
        $decorator->getAllPaginated(10);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }
}
