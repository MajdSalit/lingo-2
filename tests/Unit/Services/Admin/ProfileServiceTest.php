<?php

namespace Tests\Unit\Services\Admin;

use App\Interfaces\FileStorageServiceInterface;
use App\Models\User;
use App\Services\Admin\ProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): ProfileService
    {
        return new ProfileService(app(FileStorageServiceInterface::class));
    }

    public function test_update_personal_information_persists_the_changes(): void
    {
        $user = User::factory()->create(['first_name' => 'Old']);

        $updated = $this->service()->updatePersonalInformation($user->id, [
            'firstName' => 'Luanda', 'lastName' => 'Luanda',
            'email' => 'luanda@lingo.test', 'phoneNumber' => '+963 123 456 789',
        ]);

        $this->assertSame('Luanda', $updated->first_name);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'luanda@lingo.test']);
    }

    public function test_update_avatar_stores_the_file_and_replaces_the_old_one(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['profile_image' => url('/storage/avatars/old.jpg')]);
        Storage::disk('public')->put('avatars/old.jpg', 'x');

        // create() rather than image(): image() needs the GD extension, which is absent here
        $updated = $this->service()->updateAvatar(
            $user->id,
            UploadedFile::fake()->create('new.jpg', 50, 'image/jpeg')
        );

        $this->assertNotSame(url('/storage/avatars/old.jpg'), $updated->profile_image);
        Storage::disk('public')->assertMissing('avatars/old.jpg');
    }

    public function test_get_personal_information_returns_the_user(): void
    {
        $user = User::factory()->create();

        $this->assertSame($user->id, $this->service()->getPersonalInformation($user->id)->id);
    }
}
