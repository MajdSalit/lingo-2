<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthFeatureTest extends TestCase
{
    // This trait automatically resets the database after each test runs
    use RefreshDatabase;

    public function test_user_can_login_with_valid_credentials(): void
    {
        // 1. Arrange: Create a user in the testing database
        $user = User::factory()->create([
            'email' => 'admin@linguaphone.com',
            'password' => Hash::make('password123'),
        ]);

        // 2. Act: Hit the API endpoint
        // LoginRequest requires a device: AuthService keys tokens by device_uuid so a
        // second login from the same device replaces the old token. Without these two
        // fields the request never reaches the service — it is rejected as 422.
        $response = $this->postJson('/api/login', [
            'email' => 'admin@linguaphone.com',
            'password' => 'password123',
            'device_name' => 'iPhone 15',
            'device_uuid' => (string) Str::uuid(),
        ]);

        // 3. Assert: Verify the CDC and database state
        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'message',
                'token',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_user_cannot_login_with_invalid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@linguaphone.com',
            'password' => Hash::make('password123'),
        ]);

        // The device fields are required here too: validation runs before the
        // credential check, so omitting them yields 422 and never reaches the 401.
        $response = $this->postJson('/api/login', [
            'email' => 'admin@linguaphone.com',
            'password' => 'wrongpassword',
            'device_name' => 'iPhone 15',
            'device_uuid' => (string) Str::uuid(),
        ]);

        // Wording comes from AuthController, which pins the frontend CDC string.
        $response->assertStatus(401)
            ->assertJson([
                'status' => false,
                'message' => 'Invalid email or password.',
            ]);
    }

    public function test_authenticated_user_can_logout_and_destroy_token(): void
    {
        // 1. Arrange: Create a user and authenticate them using Sanctum
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        // 2. Act: Hit the protected logout endpoint
        $response = $this->postJson('/api/logout');

        // 3. Assert: Verify the CDC and that the token is gone
        $response->assertStatus(200)
            ->assertJson([
                'status' => true,
                'message' => 'token destroyed successfully!',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
