<?php

namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Student;
use App\Models\StudentAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_nested_and_carry_a_relative_time(): void
    {
        $user = User::factory()->create();
        $student = Student::factory()->create(['user_id' => $user->id]);

        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => Branch::factory()->create()->id,
            'alert' => 'Your class starts in 5 minutes.', 'created_at' => now()->subMinutes(5),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.notifications')
            ->assertJsonPath('data.notifications.0.description', 'Your class starts in 5 minutes.')
            ->assertJsonPath('data.notifications.0.read', false)
            ->assertJsonStructure(['data' => ['notifications' => [['id', 'category', 'icon',
                'title', 'time', 'description', 'read']]]]);
    }

    public function test_the_fcm_token_endpoint_echoes_the_documented_body(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/fcm-token', ['fcm_token' => 'dKx3v9mNqRt5sLw2'])
            ->assertOk()
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('data.fcm_token', 'dKx3v9mNqRt5sLw2');
    }

    public function test_the_fcm_token_is_required(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/fcm-token', [])->assertStatus(422);
    }
}
