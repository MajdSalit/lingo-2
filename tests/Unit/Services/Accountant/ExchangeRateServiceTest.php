<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Services\Accountant\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExchangeRateServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_newest_row_is_the_current_rate(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000, 'notes' => 'opening']);
        $newer = ExchangeRate::create(['syp_new_rate' => 15200, 'notes' => 'morning']);

        $this->assertSame($newer->id, (new ExchangeRateService)->current()->id);
        $this->assertSame(15200.0, (new ExchangeRateService)->currentRate());
    }

    public function test_updating_inserts_a_row_rather_than_overwriting(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000]);
        $employee = Employee::factory()->create();

        (new ExchangeRateService)->update(['syp_new_rate' => 15200, 'notes' => 'market'], $employee->id);

        // History is the point: the old rate must still be readable.
        $this->assertDatabaseCount('exchange_rates', 2);
        $this->assertDatabaseHas('exchange_rates', ['syp_new_rate' => 15000]);
        $this->assertSame(15200.0, (new ExchangeRateService)->currentRate());
    }

    public function test_an_empty_table_falls_back_to_a_safe_rate(): void
    {
        // Nothing seeded. currentRate() is called by treasury and payroll on every
        // write, so it must never divide-by-zero or throw.
        $this->assertSame(1.0, (new ExchangeRateService)->currentRate());
        $this->assertNull((new ExchangeRateService)->current());
    }

    public function test_history_is_newest_first(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000]);
        ExchangeRate::create(['syp_new_rate' => 15200]);

        $page = (new ExchangeRateService)->history(10);

        $this->assertSame(15200.0, (float) $page->items()[0]->syp_new_rate);
    }
}
