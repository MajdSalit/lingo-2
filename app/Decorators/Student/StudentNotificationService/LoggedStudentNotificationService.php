<?php

namespace App\Decorators\Student\StudentNotificationService;

use App\Interfaces\Student\StudentNotificationServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentNotificationService implements StudentNotificationServiceInterface
{
    public function __construct(private StudentNotificationServiceInterface $innerService) {}

    public function getNotifications(int $studentId): Collection
    {
        $start = microtime(true);
        Log::info("[StudentNotificationService] Fetching notifications for Student ID: {$studentId}");

        try {
            $result = $this->innerService->getNotifications($studentId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentNotificationService] Fetched notifications for Student ID: {$studentId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentNotificationService] FAILED for Student ID: {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function storeFcmToken(int $userId, string $token): void
    {
        Log::info("[StudentNotificationService] Storing FCM token for User ID: {$userId}");

        try {
            $this->innerService->storeFcmToken($userId, $token);
        } catch (\Exception $e) {
            Log::error("[StudentNotificationService] FAILED to store FCM token for User ID: {$userId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
