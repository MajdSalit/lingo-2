<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\WorkingHoursService\CachedWorkingHoursService;
use App\Interfaces\Admin\WorkingHoursServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedWorkingHoursServiceTest extends TestCase
{
    public function test_edit_forgets_the_cached_working_hours(): void
    {
        Cache::put('working_hours_2', 'stale');

        $inner = Mockery::mock(WorkingHoursServiceInterface::class);
        $inner->shouldReceive('editWorkingHours')->once()->andReturn(new Collection);

        (new CachedWorkingHoursService($inner))->editWorkingHours(2, []);

        $this->assertNull(Cache::get('working_hours_2'));
    }

    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(WorkingHoursServiceInterface::class);
        $inner->shouldReceive('getWorkingHours')->once()->andReturn(new Collection);

        $decorator = new CachedWorkingHoursService($inner);
        $decorator->getWorkingHours(2);
        $decorator->getWorkingHours(2);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }
}
