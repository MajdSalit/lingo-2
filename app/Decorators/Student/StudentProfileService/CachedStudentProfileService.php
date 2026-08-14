<?php

namespace App\Decorators\Student\StudentProfileService;

use App\Interfaces\Student\StudentProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

class CachedStudentProfileService implements StudentProfileServiceInterface
{
    public function __construct(private StudentProfileServiceInterface $innerService) {}

    public function getProfile(int $studentId): array
    {
        return Cache::remember("student_profile_{$studentId}", 3600,
            fn () => $this->innerService->getProfile($studentId));
    }

    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User
    {
        $result = $this->innerService->updateProfile($userId, $data, $avatar);

        // The read is keyed by student id, the write by user id — they are different
        // numbers, so the student row is what maps one to the other.
        if ($studentId = $result->student?->id) {
            Cache::forget("student_profile_{$studentId}");
        }

        return $result;
    }
}
