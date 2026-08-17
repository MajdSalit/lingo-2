<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SCAFFOLD ONLY — Admin "Finanace" contract, task 5.
 *
 * The routes for these methods are registered in routes/admin.php so that
 * `php artisan route:list` resolves while the implementation lands. Every method
 * answers 501 until it is written; none of them touches the database.
 *
 * Replace this file wholesale when implementing the task. Do not add routes —
 * they already exist.
 */
class CashboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function storeTransaction(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function handover(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }

    public function accountantCashbox(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Not implemented yet.',
            'data' => null,
        ], 501);
    }
}
