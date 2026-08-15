<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->actor = User::factory()->create(['first_name' => 'Samer', 'last_name' => 'Homsi']);
        Employee::factory()->create([
            'user_id' => $this->actor->id,
            'branch_id' => $this->branch->id,
            'job_title' => 'Accountant',
        ]);

        Sanctum::actingAs($this->actor);
    }

    public function test_the_staff_list_returns_a_row_per_employee(): void
    {
        $response = $this->getJson('/api/accountant/users')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    ['id', 'full_name', 'job_title', 'branch_id', 'branch_name'],
                ],
            ]);

        $row = collect($response->json('data'))->firstWhere('id', $this->actor->id);

        $this->assertNotNull($row, 'the acting employee is missing from the staff list');
        $this->assertSame('Samer Homsi', $row['full_name']);
        $this->assertSame('Accountant', $row['job_title']);
        $this->assertSame($this->branch->id, $row['branch_id']);
        $this->assertSame($this->branch->name, $row['branch_name']);
    }

    public function test_creating_a_staff_user_returns_201_and_persists_the_user(): void
    {
        $role = Role::create(['name' => 'Secretary']);

        $this->postJson('/api/accountant/users', [
            'first_name' => 'Rana',
            'middle_name' => 'Ahmad',
            'last_name' => 'Khoury',
            'email' => 'rana.khoury@example.com',
            'phone_number' => '0999123456',
            'password' => 'password123',
            'role_id' => $role->id,
        ])
            ->assertStatus(201)
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('users', ['email' => 'rana.khoury@example.com']);

        $created = User::where('email', 'rana.khoury@example.com')->firstOrFail();

        $this->assertDatabaseHas('employees', [
            'user_id' => $created->id,
            'branch_id' => $this->branch->id,
        ]);
        $this->assertDatabaseHas('role_user', [
            'user_id' => $created->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_a_duplicate_email_is_rejected_with_422(): void
    {
        $role = Role::create(['name' => 'Secretary']);

        $this->postJson('/api/accountant/users', [
            'first_name' => 'Rana',
            'middle_name' => 'Ahmad',
            'last_name' => 'Khoury',
            'email' => $this->actor->email,
            'phone_number' => '0999123456',
            'password' => 'password123',
            'role_id' => $role->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }
}
