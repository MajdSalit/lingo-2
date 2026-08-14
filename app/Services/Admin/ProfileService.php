<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\ProfileServiceInterface;
use App\Interfaces\FileStorageServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Override;

class ProfileService implements ProfileServiceInterface
{
    public function __construct(private readonly FileStorageServiceInterface $fileStorage) {}

    #[Override]
    public function getPersonalInformation(int $userId): User
    {
        return User::findOrFail($userId);
    }

    #[Override]
    public function updatePersonalInformation(int $userId, array $data): User
    {
        $user = User::findOrFail($userId);

        // Contract field => column: firstName->first_name, phoneNumber->phone_number
        $user->update([
            'first_name' => $data['firstName'],
            'last_name' => $data['lastName'],
            'email' => $data['email'],
            'phone_number' => $data['phoneNumber'],
        ]);

        return $user->fresh();
    }

    #[Override]
    public function updateAvatar(int $userId, UploadedFile $avatar): User
    {
        $user = User::findOrFail($userId);
        $old = $user->profile_image;

        // Store first, then drop the old one: if the store throws, the user keeps
        // the avatar they already had.
        $user->update(['profile_image' => $this->fileStorage->store($avatar, 'avatars')]);

        if ($old) {
            $this->fileStorage->delete($old);
        }

        return $user->fresh();
    }
}
