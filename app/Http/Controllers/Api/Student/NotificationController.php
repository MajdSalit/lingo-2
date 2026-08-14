<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\StoreFcmTokenRequest;
use App\Http\Resources\Student\StudentNotificationResource;
use App\Interfaces\Student\StudentNotificationServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(
        private readonly StudentNotificationServiceInterface $notificationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Notifications retrieved successfully.',
            'data' => [
                'notifications' => StudentNotificationResource::collection(
                    $this->notificationService->getNotifications($student->id)
                ),
            ],
        ], 200);
    }

    public function storeFcmToken(StoreFcmTokenRequest $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $token = $request->validated()['fcm_token'];
        $this->notificationService->storeFcmToken($request->user()->id, $token);

        return response()->json([
            'status' => true,
            'message' => 'FCM token send successfully.',
            'data' => [
                'user_id' => $request->user()->id,
                'fcm_token' => $token,
                'updated_at' => now()->toIso8601ZuluString(),
            ],
        ], 200);
    }
}
