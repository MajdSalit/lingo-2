<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SCAFFOLD ONLY — Admin "Finanace" contract, tasks 6 and 7.
 *
 * The routes for these methods are registered in routes/admin.php so that
 * `php artisan route:list` resolves while the implementation lands. Every method
 * answers 501 until it is written; none of them touches the database.
 *
 * Replace this file wholesale when implementing the task. Do not add routes —
 * they already exist.
 */
class ReportsController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function financial(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function inventory(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function complaints(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function resolveComplaint(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function announcements(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function storeAnnouncement(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function updateAnnouncement(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function deleteAnnouncement(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }
}
