<?php

namespace App\Interfaces\Student;

use Illuminate\Database\Eloquent\Collection;

interface StudentNotificationServiceInterface
{
    public function getNotifications(int $studentId): Collection;

    /** `users` has no fcm_token column — the value is logged, not stored. */
    public function storeFcmToken(int $userId, string $token): void;
}
