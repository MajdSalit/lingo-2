<?php

namespace App\Services\Student;

use App\Interfaces\Student\StudentNotificationServiceInterface;
use App\Models\StudentAlert;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Override;

class StudentNotificationService implements StudentNotificationServiceInterface
{
    #[Override]
    public function getNotifications(int $studentId): Collection
    {
        return StudentAlert::withoutGlobalScopes()
            ->where('student_id', $studentId)
            // id breaks the tie: alerts written in the same second would otherwise come
            // back in whatever order the engine felt like.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    #[Override]
    public function storeFcmToken(int $userId, string $token): void
    {
        // TODO: Calculate dynamically later — `users` has no fcm_token column and no
        // migration may be added, so the token is logged and discarded.
        Log::info('[StudentNotificationService] FCM token received', [
            'user_id' => $userId,
            'token' => $token,
        ]);
    }
}
