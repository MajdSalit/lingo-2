<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\RemovedUserResource;
use App\Interfaces\Admin\RemovedUserServiceInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class RemovedUserController extends Controller
{
    public function __construct(
        private readonly RemovedUserServiceInterface $removedUserService,
    ) {}

    public function getAllRemovedUsers(): JsonResponse
    {
        $users = $this->removedUserService->getAllRemovedUsersPaginated(10);

        return response()->json([
            'status' => true,
            'message' => 'Removed users retrieved successfully.',
            'data' => [
                'items' => RemovedUserResource::collection($users->items()),
                'pagination' => [
                    'totalItems' => $users->total(),
                    'pageSize' => $users->perPage(),
                    'currentPage' => $users->currentPage(),
                    'totalPages' => $users->lastPage(),
                    'nextPageUrl' => $users->nextPageUrl(),
                ],
            ],
        ], 200);
    }

    public function activateRemovedUser(int $id): JsonResponse
    {
        try {
            $this->removedUserService->activate($id);
        } catch (ModelNotFoundException) {
            return response()->json(['status' => false, 'message' => 'Removed user not found.'], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'User has been activated successfully.',
            // stdClass, not [], so this serialises as {} rather than [] per the contract
            'data' => new \stdClass,
        ], 200);
    }
}
