<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeRegistrationFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_admin_can_register_new_employee_to_their_branch(): void
    {
        // 1. Arrange: Setup the relational data
        $branch = Branch::factory()->create(['id' => 1]);
        $role = Role::factory()->create(['id' => 3]); // Teacher Role

        // Create the Admin User and their connected Employee record
        $adminUser = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $adminUser->id,
            'branch_id' => $branch->id,
        ]);

        // Authenticate as the Admin
        Sanctum::actingAs($adminUser, ['*']);

        $payload = [
            'first_name' => 'maya',
            'middle_name' => 'samir',
            'last_name' => 'abo',
            // no user_name: the column is commented out in the users migration and in
            // CreateEmployeeRequest, so nothing accepts or stores one
            'email' => 'mayaabodehen@gmail.com',
            'phone_number' => '0940762515',
            'password' => 'password123',
            'role_id' => $role->id,
        ];

        // 2. Act: Post to the endpoint. The route is /createEmployee — there is no
        // /api/employees, and hitting it 404s before the middleware ever runs.
        $response = $this->postJson('/api/createEmployee', $payload);

        // 3. Assert: Validate the strict CDC response
        $response->assertStatus(201)
            ->assertJson([
                'status' => true,
                'message' => 'user has been created successfully!',
            ]);

        // 4. Assert: Validate Database Transaction & Multi-tenancy integrity
        $this->assertDatabaseHas('users', [
            'email' => 'mayaabodehen@gmail.com',
            'first_name' => 'maya',
        ]);

        // Find the newly created user to check their employee record
        $newUser = User::where('email', 'mayaabodehen@gmail.com')->first();

        // Crucial Check: Ensure the new employee was assigned the ADMIN'S branch_id
        $this->assertDatabaseHas('employees', [
            'user_id' => $newUser->id,
            'branch_id' => $branch->id,
        ]);
    }

    public function test_unauthenticated_user_cannot_access_employee_registration(): void
    {
        // Act without Sanctum::actingAs()
        $response = $this->postJson('/api/createEmployee', []);

        // Assert Sanctum middleware blocks the request
        $response->assertStatus(401);
    }
}
