<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Branch;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentRegistrationFeatureTest extends TestCase
{
    // CRITICAL: This trait tells Laravel to wipe the SQLite database 
    // and run your migrations fresh before every single test.
    use RefreshDatabase; 

    /**
     * Test the full API lifecycle for Student Registration.
     * Requirement: Docx Plan -> Integration/System Test (دورة حياة كاملة لتسجيل الطالب)
     */
    public function test_an_authenticated_employee_can_register_a_new_student(): void
    {
        // 1. Arrange: Create the infrastructure
        $branch = Branch::factory()->create(['name' => 'Damascus Branch']);
        
        // Create a User and make them an Employee at the Damascus branch
        $user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id
        ]);

        // Sanctum::actingAs() simulates a logged-in user with a valid Bearer Token!
        Sanctum::actingAs($user);

        // The Payload matching your frontend CDC (Consumer Driven Contract)
        $payload = [
            'first_name' => 'Ahmad',
            'last_name' => 'Al-Syri',
            'email' => 'ahmad@example.com',
            'phone' => '0999123456',
            // Notice we DO NOT send branch_id. The system should infer it from the Employee!
        ];

        // 2. Act: Hit the API Endpoint
        $response = $this->postJson('/api/students', $payload);

        // 3. Assert: Check the HTTP status and JSON structure
        $response->assertStatus(201)
                 ->assertJsonStructure([
                     'status',
                     'message',
                     'data' => [
                         'id',
                         'first_name',
                         'branch_id'
                     ]
                 ]);

        // 4. Assert: Check the Database physically has the record
        $this->assertDatabaseHas('students', [
            'email' => 'ahmad@example.com',
            'branch_id' => $branch->id // Proves multi-tenancy works!
        ]);
    }
}