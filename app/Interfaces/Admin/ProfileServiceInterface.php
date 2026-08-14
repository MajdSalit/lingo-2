<?php

namespace App\Interfaces\Admin;

use App\Models\User;
use Illuminate\Http\UploadedFile;

interface ProfileServiceInterface
{
    public function getPersonalInformation(int $userId): User;

    public function updatePersonalInformation(int $userId, array $data): User;

    public function updateAvatar(int $userId, UploadedFile $avatar): User;
}
