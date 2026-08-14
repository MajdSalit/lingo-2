<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAvatarRequest;
use App\Http\Requests\Admin\UpdatePersonalInformationRequest;
use App\Http\Resources\Admin\PersonalInformationResource;
use App\Interfaces\Admin\ProfileServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function __construct(
        private readonly ProfileServiceInterface $profileService,
    ) {}

    public function getPersonalInformation(Request $request): JsonResponse
    {
        $user = $this->profileService->getPersonalInformation($request->user()->id);

        return response()->json([
            'status' => true,
            'message' => 'Personal information retrieved successfully.',
            'data' => new PersonalInformationResource($user),
        ], 200);
    }

    public function updatePersonalInformation(UpdatePersonalInformationRequest $request): JsonResponse
    {
        $user = $this->profileService->updatePersonalInformation(
            $request->user()->id,
            $request->validated()
        );

        return response()->json([
            'status' => true,
            'message' => 'Personal information updated successfully.',
            'data' => new PersonalInformationResource($user),
        ], 200);
    }

    public function updateAvatar(UpdateAvatarRequest $request): JsonResponse
    {
        $user = $this->profileService->updateAvatar(
            $request->user()->id,
            $request->file('avatar')
        );

        // This contract returns only the new avatar URL, not the whole profile.
        return response()->json([
            'status' => true,
            'message' => 'Avatar updated successfully.',
            'data' => ['avatarUrl' => $user->profile_image],
        ], 200);
    }
}
