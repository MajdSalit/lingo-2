<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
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
     *
     * NOT YET IMPLEMENTED. There is no Admin student-registration endpoint: POST
     * /api/students does not exist in routes/api.php and Admin\StudentController has
     * no create method, so this 404s. It is deliberately NOT repointed at POST
     * /api/accountant/students — that is a different, richer contract (it requires
     * course_id and total_fee_syp_new and returns a student_code, because it registers
     * AND enrols AND takes the first payment). Pointing this test there would replace
     * the case rather than fix it. Tagged @group future per CLAUDE.md so CI's
     * --exclude-group=future skips it, and skipped explicitly so an unfiltered local
     * run stays green too. Delete the skip once the Admin endpoint exists.
     *
     * @group future
     */
    public function test_an_authenticated_employee_can_register_a_new_student(): void
    {
        $this->markTestSkipped('POST /api/students (Admin student registration) is not implemented yet.');

        // 1. Arrange: Create the infrastructure
        $branch = Branch::factory()->create(['name' => 'Damascus Branch']);

        // Create a User and make them an Employee at the Damascus branch
        $user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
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
                    'branch_id',
                ],
            ]);

        // 4. Assert: Check the Database physically has the record
        $this->assertDatabaseHas('students', [
            'email' => 'ahmad@example.com',
            'branch_id' => $branch->id, // Proves multi-tenancy works!
        ]);
    }
}
