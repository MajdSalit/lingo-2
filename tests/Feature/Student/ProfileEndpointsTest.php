<?php

namespace Tests\Feature\Student;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_profile_builds_a_name_from_the_three_columns(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Omar', 'middle_name' => 'Khaled', 'last_name' => 'Alhadi',
        ]);
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Omar Khaled Alhadi')
            ->assertJsonPath('data.user.courses_completed', 0)
            ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email', 'phone',
                'avatar', 'level', 'courses_completed'],
                'certificates']]);
    }

    public function test_updating_over_post_stores_the_avatar(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->post('/api/v1/update-profile', [
            'first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '+963933123456',
            'avatar' => UploadedFile::fake()->image('me.jpg'),
        ])->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'first_name' => 'Omar']);
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }

    public function test_updating_over_put_works_for_the_text_fields(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/update-profile', [
            'first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '+963933123456',
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'last_name' => 'Alhadi']);
    }

    public function test_updating_rejects_a_missing_name(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/update-profile', ['phone_number' => '1'])->assertStatus(422);
    }
}
