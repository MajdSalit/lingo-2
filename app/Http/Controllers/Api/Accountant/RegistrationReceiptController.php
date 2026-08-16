<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\CollectRegistrationReceiptRequest;
use App\Http\Requests\Accountant\IndexRegistrationReceiptsRequest;
use App\Http\Resources\Accountant\RegistrationReceiptResource;
use App\Interfaces\Accountant\RegistrationReceiptServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The registration collection queue (phase 4, spec §4 endpoints 9-10).
 *
 * Both routes are the caller's own branch: the queue is a worklist for the counter that
 * issued it, and the collection is a mutation, which spec §4.1 fences. Neither rule is
 * checked here — which receipt may be collected depends on the row, and a controller in
 * this codebase does not touch models. The service answers 403 and 409, and the
 * strict-match 400, through AccountantApiException.
 */
class RegistrationReceiptController extends Controller
{
    public function __construct(
        private readonly RegistrationReceiptServiceInterface $registrationReceiptService,
    ) {}

    private function branchId(Request $request): ?int
    {
        return $request->user()->employee?->branch_id;
    }

    private function noBranchResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized. Your account is not linked to a branch.',
        ], 403);
    }

    public function index(IndexRegistrationReceiptsRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->registrationReceiptService->index(
            $request->only(['status', 'search']),
            $branchId,
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Registration receipts retrieved successfully.',
            'data' => RegistrationReceiptResource::collection($page->items()),
            // Root-level sibling of `data`, matching the rest of the Accountant API.
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function collect(CollectRegistrationReceiptRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Registration receipt collected successfully.',
            'data' => new RegistrationReceiptResource($this->registrationReceiptService->collect(
                $id, $request->validated(), $branchId, $request->user()->employee->id
            )),
            // 201 like every other Accountant POST that creates a row — this one creates
            // the treasury voucher the receipt then points at.
        ], 201);
    }
}
