<?php

namespace App\Interfaces\Student;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

interface StudentProfileServiceInterface
{
    /** @return array{user: User, certificates: Collection, completed_count: int} */
    public function getProfile(int $studentId): array;

    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User;
}
