<?php

namespace App\Decorators\Student\StudentNotificationService;

use App\Interfaces\Student\StudentNotificationServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentNotificationService implements StudentNotificationServiceInterface
{
    public function __construct(private StudentNotificationServiceInterface $innerService) {}

    public function getNotifications(int $studentId): Collection
    {
        // Alerts are written by staff, not by anything on this service.
        return Cache::remember("student_notifications_{$studentId}", 3600,
            fn () => $this->innerService->getNotifications($studentId));
    }

    public function storeFcmToken(int $userId, string $token): void
    {
        // Nothing is stored, so there is no cached read to drop.
        $this->innerService->storeFcmToken($userId, $token);
    }
}
