<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\UpdateStudentProfileRequest;
use App\Http\Resources\Student\StudentCertificateResource;
use App\Http\Resources\Student\StudentProfileResource;
use App\Interfaces\Student\StudentProfileServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentProfileServiceInterface $profileService) {}

    public function show(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $profile = $this->profileService->getProfile($student->id);

        return response()->json([
            'status' => true,
            'message' => 'User profile retrieved successfully.',
            'data' => [
                'user' => new StudentProfileResource(
                    $profile['user'], $profile['completed_count']
                ),
                'certificates' => StudentCertificateResource::collection($profile['certificates']),
            ],
        ], 200);
    }

    public function update(UpdateStudentProfileRequest $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $this->profileService->updateProfile(
            $request->user()->id, $request->validated(), $request->file('avatar')
        );

        return response()->json([
            'status' => true,
            'message' => 'Profile updated successfully.',
        ], 200);
    }
}
