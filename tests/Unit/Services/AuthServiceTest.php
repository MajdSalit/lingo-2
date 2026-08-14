<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthServiceTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = [
        'device_name' => 'Pixel 8',
        'device_uuid' => '3f2504e0-4f89-11d3-9a0c-0305e82c3301',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // login() fires a NewDeviceLoginAlert; nothing here is testing mail delivery
        Notification::fake();
    }

    public function test_login_returns_a_token_for_valid_credentials(): void
    {
        User::factory()->create([
            'email' => 'admin@lingo.test',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        $token = (new AuthService)->login([
            'email' => 'admin@lingo.test', 'password' => 'password123',
        ] + self::DEVICE);

        $this->assertNotNull($token);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_login_returns_null_for_a_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'admin@lingo.test', 'password' => Hash::make('password123'),
        ]);

        $token = (new AuthService)->login([
            'email' => 'admin@lingo.test', 'password' => 'wrongpassword',
        ] + self::DEVICE);

        $this->assertNull($token);
    }

    public function test_login_returns_null_for_an_inactive_user(): void
    {
        User::factory()->create([
            'email' => 'inactive@lingo.test',
            'password' => Hash::make('password123'),
            'is_active' => false,
        ]);

        $token = (new AuthService)->login([
            'email' => 'inactive@lingo.test', 'password' => 'password123',
        ] + self::DEVICE);

        $this->assertNull($token);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_logging_in_twice_from_one_device_leaves_a_single_token(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@lingo.test', 'password' => Hash::make('password123'),
        ]);
        $service = new AuthService;
        $credentials = ['email' => 'admin@lingo.test', 'password' => 'password123'] + self::DEVICE;

        $service->login($credentials);
        $service->login($credentials);

        // The old token for the same device_uuid is deleted on each login
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertSame(1, $user->tokens()->count());
    }
}
