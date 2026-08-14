<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExchangeRateEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => Branch::factory()->create()->id,
        ]);
        Sanctum::actingAs($this->user);
    }

    public function test_the_current_rate_is_returned_in_the_project_envelope(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000, 'notes' => 'opening']);

        $this->getJson('/api/accountant/settings/exchange-rates')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.syp_new_rate', 15000)
            ->assertJsonMissingPath('data.syp_old_rate');
    }

    public function test_an_unset_rate_returns_null_rather_than_erroring(): void
    {
        $this->getJson('/api/accountant/settings/exchange-rates')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_updating_records_who_changed_it(): void
    {
        $this->putJson('/api/accountant/settings/exchange-rates', [
            'syp_new_rate' => 15200, 'notes' => 'morning adjustment',
        ])
            ->assertOk()
            ->assertJsonPath('data.syp_new_rate', 15200)
            ->assertJsonPath('data.updated_by', trim("{$this->user->first_name} {$this->user->last_name}"));
    }

    public function test_a_non_positive_rate_is_rejected(): void
    {
        // A zero rate would divide-by-zero every USD conversion downstream.
        $this->putJson('/api/accountant/settings/exchange-rates', ['syp_new_rate' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('syp_new_rate');
    }

    public function test_history_returns_every_rate_newest_first_with_pagination(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000]);
        ExchangeRate::create(['syp_new_rate' => 15200]);

        $this->getJson('/api/accountant/settings/exchange-rates/history')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.syp_new_rate', 15200)
            ->assertJsonPath('pagination.total_items', 2);
    }
}
