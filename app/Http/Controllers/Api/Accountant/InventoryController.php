<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ActionSupplyRequestRequest;
use App\Http\Requests\Accountant\StoreSupplyRequestRequest;
use App\Http\Requests\Accountant\UpdateSupplyRequestRequest;
use App\Http\Resources\Accountant\InventoryItemStockResource;
use App\Http\Resources\Accountant\SupplyRequestResource;
use App\Interfaces\Accountant\InventoryServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Stock reads for the warehouse and for a branch (endpoints 1-2 of the inventory folder)
 * and the supply-request workflow (endpoints 3-6). The adjustment, reconciliation and
 * claim methods land here in Tasks 6 and 7.
 *
 * The branch rules of spec §2.2 are NOT checked here: which branch may edit, cancel or
 * action a request depends on the row, and a controller in this codebase does not touch
 * Eloquent. The services raise AccountantApiException instead, which renders 403/409 in
 * this same envelope.
 *
 * Same shape as CertificateController: the interface is constructor-injected, the
 * caller's branch is derived once, and an account with no employee record is turned away
 * with 403 before any service call.
 */
class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryServiceInterface $inventoryService,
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

    public function main(Request $request): JsonResponse
    {
        // The branch is not passed down — the warehouse is resolved from its flag — but
        // an accountant with no branch is still not a caller this API knows how to serve,
        // and every other Accountant endpoint refuses them here.
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->stockResponse(
            $this->inventoryService->mainStock(),
            'Main warehouse stock retrieved successfully.'
        );
    }

    public function branch(Request $request, int $branchId): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // $branchId is the branch being READ, which may be any branch: cross-branch
        // visibility is the feature (spec §2.2). It is deliberately not compared against
        // the caller's own branch.
        return $this->stockResponse(
            $this->inventoryService->branchStock($branchId),
            'Branch stock retrieved successfully.'
        );
    }

    public function storeRequest(StoreSupplyRequestRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->requestResponse(
            new SupplyRequestResource($this->inventoryService->createRequest(
                $request->validated(), $branchId, $request->user()->employee->id
            )),
            'Supply request raised successfully.',
            201
        );
    }

    public function updateRequest(UpdateSupplyRequestRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->requestResponse(
            new SupplyRequestResource(
                $this->inventoryService->updateRequest($id, $request->validated(), $branchId)
            ),
            'Supply request updated successfully.'
        );
    }

    public function cancelRequest(Request $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->requestResponse(
            new SupplyRequestResource($this->inventoryService->cancelRequest($id, $branchId)),
            'Supply request cancelled successfully.'
        );
    }

    public function actionRequest(ActionSupplyRequestRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->requestResponse(
            new SupplyRequestResource($this->inventoryService->actionRequest(
                $id, $request->validated(), $branchId, $request->user()->employee->id
            )),
            // One message for both verbs: the caller reads the outcome off `status`, and
            // an approval also gets `shipment_id`.
            'Supply request actioned successfully.'
        );
    }

    /** The resource is built by the caller so no model type reaches this controller. */
    private function requestResponse(SupplyRequestResource $supplyRequest, string $message, int $status = 200): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $supplyRequest,
        ], $status);
    }

    /**
     * @param  array{stats: array<string, int>, items: Collection}  $result
     */
    private function stockResponse(array $result, string $message): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            // No pagination sibling here: both endpoints return one location's whole
            // shelf, and the stats are only true of the full set.
            'data' => [
                'stats' => $result['stats'],
                'items' => InventoryItemStockResource::collection($result['items']),
            ],
        ], 200);
    }
}
