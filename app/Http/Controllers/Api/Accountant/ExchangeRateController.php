<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\UpdateExchangeRateRequest;
use App\Http\Resources\Accountant\ExchangeRateResource;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
    ) {}

    public function show(): JsonResponse
    {
        $rate = $this->exchangeRateService->current();

        return response()->json([
            'status' => true,
            'message' => 'Exchange rate retrieved successfully.',
            'data' => $rate ? new ExchangeRateResource($rate) : null,
        ], 200);
    }

    public function update(UpdateExchangeRateRequest $request): JsonResponse
    {
        if (! $employeeId = $request->user()->employee?->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        return response()->json([
            'status' => true,
            'message' => 'Exchange rate updated successfully.',
            'data' => new ExchangeRateResource(
                $this->exchangeRateService->update($request->validated(), $employeeId)
            ),
        ], 200);
    }

    public function history(Request $request): JsonResponse
    {
        $page = $this->exchangeRateService->history($request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'message' => 'Exchange rate history retrieved successfully.',
            'data' => ExchangeRateResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
