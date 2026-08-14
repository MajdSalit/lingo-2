<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\InstituteService\CachedInstituteService;
use App\Interfaces\Admin\InstituteServiceInterface;
use App\Models\Branch;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedInstituteServiceTest extends TestCase
{
    public function test_update_forgets_the_cached_institute_information(): void
    {
        Cache::put('institute_info_2', 'stale');

        $inner = Mockery::mock(InstituteServiceInterface::class);
        $inner->shouldReceive('updateInstituteInformation')->once()->andReturn(new Branch);

        (new CachedInstituteService($inner))->updateInstituteInformation(2, []);

        $this->assertNull(Cache::get('institute_info_2'));
    }

    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(InstituteServiceInterface::class);
        $inner->shouldReceive('getInstituteInformation')->once()->andReturn(new Branch);

        $decorator = new CachedInstituteService($inner);
        $decorator->getInstituteInformation(2);
        $decorator->getInstituteInformation(2);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }
}
