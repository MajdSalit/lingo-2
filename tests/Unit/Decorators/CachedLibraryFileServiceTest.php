<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\LibraryFileService\CachedLibraryFileService;
use App\Interfaces\Admin\LibraryFileServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Mockery;
use Tests\TestCase;

class CachedLibraryFileServiceTest extends TestCase
{
    /** This service has no write methods, so cache-hit behaviour is all there is to assert. */
    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(LibraryFileServiceInterface::class);
        $inner->shouldReceive('getAllLanguagesFiles')->once()
            ->andReturn(new LengthAwarePaginator([], 0, 10));

        $decorator = new CachedLibraryFileService($inner);
        $decorator->getAllLanguagesFiles(10);
        $decorator->getAllLanguagesFiles(10);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }

    public function test_a_different_page_size_is_a_different_cache_key(): void
    {
        $inner = Mockery::mock(LibraryFileServiceInterface::class);
        $inner->shouldReceive('getAllLanguagesFiles')->twice()
            ->andReturn(new LengthAwarePaginator([], 0, 10));

        $decorator = new CachedLibraryFileService($inner);
        $decorator->getAllLanguagesFiles(10);
        $decorator->getAllLanguagesFiles(25);   // different perPage => must reach the inner service

        $this->addToAssertionCount(1);
    }
}
