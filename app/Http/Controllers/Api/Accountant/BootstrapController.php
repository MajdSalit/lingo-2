<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Accountant\BootstrapResource;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BootstrapController extends Controller
{
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;

        if (! $employee) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        $employee->load(['user', 'branch']);

        return response()->json([
            'status' => true,
            'message' => 'Bootstrap data retrieved successfully.',
            'data' => new BootstrapResource([
                'employee' => $employee,
                'rate' => $this->exchangeRateService->current(),
            ]),
        ], 200);
    }
}
