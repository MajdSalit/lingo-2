<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\FinanceService\CachedFinanceService;
use App\Interfaces\Admin\FinanceServiceInterface;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedFinanceServiceTest extends TestCase
{
    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(FinanceServiceInterface::class);
        $inner->shouldReceive('getAllInvoices')->once()->andReturn(['items' => [], 'pagination' => []]);

        $decorator = new CachedFinanceService($inner);
        $decorator->getAllInvoices(8);
        $decorator->getAllInvoices(8);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }

    public function test_edit_salary_busts_the_cached_reads(): void
    {
        Cache::put('finance_version', 2);

        $inner = Mockery::mock(FinanceServiceInterface::class);
        $inner->shouldReceive('editSalary')->once()->andReturn([]);

        (new CachedFinanceService($inner))->editSalary(15, ['amount' => 550, 'currency' => 'USD']);

        $this->assertSame(3, Cache::get('finance_version'));
    }

    public function test_different_salary_filters_use_different_cache_keys(): void
    {
        $inner = Mockery::mock(FinanceServiceInterface::class);
        $inner->shouldReceive('getSalaries')->twice()->andReturn(['items' => [], 'pagination' => []]);

        $decorator = new CachedFinanceService($inner);
        $decorator->getSalaries(['role' => 'Teacher']);
        $decorator->getSalaries(['role' => 'Secretary']);   // different filters => must reach inner

        $this->addToAssertionCount(1);
    }
}
