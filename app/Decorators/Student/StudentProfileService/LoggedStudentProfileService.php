<?php

namespace App\Decorators\Student\StudentProfileService;

use App\Interfaces\Student\StudentProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class LoggedStudentProfileService implements StudentProfileServiceInterface
{
    public function __construct(private StudentProfileServiceInterface $innerService) {}

    public function getProfile(int $studentId): array
    {
        $start = microtime(true);
        Log::info("[StudentProfileService] Fetching profile for Student ID: {$studentId}");

        try {
            $result = $this->innerService->getProfile($studentId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentProfileService] Fetched profile for Student ID: {$studentId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentProfileService] FAILED to fetch profile for Student ID: {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User
    {
        $start = microtime(true);
        Log::info("[StudentProfileService] Updating profile for User ID: {$userId}");

        try {
            $result = $this->innerService->updateProfile($userId, $data, $avatar);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentProfileService] Updated profile for User ID: {$userId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentProfileService] FAILED to update profile for User ID: {$userId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
