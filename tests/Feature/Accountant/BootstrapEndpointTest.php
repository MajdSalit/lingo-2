<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BootstrapEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_returns_user_branch_rate_and_settings(): void
    {
        $branch = Branch::factory()->create(['require_100_dollar_serial' => true]);
        $user = User::factory()->create(['first_name' => 'Samer', 'last_name' => 'Homsi']);
        Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $branch->id, 'job_title' => 'Accountant',
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
        Sanctum::actingAs($user);

        $this->getJson('/api/accountant/system/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.current_user.full_name', 'Samer Homsi')
            ->assertJsonPath('data.current_user.branch_id', $branch->id)
            ->assertJsonPath('data.current_user.branch_name', $branch->name)
            ->assertJsonPath('data.current_exchange_rate.syp_new_rate', 15000)
            ->assertJsonPath('data.branch_settings.require_100_dollar_serial', true)
            ->assertJsonStructure(['data' => ['server_time']]);
    }

    public function test_a_user_with_no_employee_profile_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/system/bootstrap')
            ->assertStatus(403)
            ->assertJsonPath('status', false);
    }
}
