<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ActionSupplyRequestRequest;
use App\Http\Requests\Accountant\ApplyReconciliationRequest;
use App\Http\Requests\Accountant\ClaimDeliverableRequest;
use App\Http\Requests\Accountant\DispenseInventoryRequest;
use App\Http\Requests\Accountant\IndexInventoryOperationsRequest;
use App\Http\Requests\Accountant\StoreInventoryAdjustmentRequest;
use App\Http\Requests\Accountant\StoreInventoryItemRequest;
use App\Http\Requests\Accountant\StoreSupplyRequestRequest;
use App\Http\Requests\Accountant\UpdateSupplyRequestRequest;
use App\Http\Resources\Accountant\InventoryAdjustmentResource;
use App\Http\Resources\Accountant\InventoryDiscrepancyResource;
use App\Http\Resources\Accountant\InventoryItemStockResource;
use App\Http\Resources\Accountant\InventoryOperationResource;
use App\Http\Resources\Accountant\StudentDeliverableResource;
use App\Http\Resources\Accountant\SupplyRequestResource;
use App\Interfaces\Accountant\InventoryServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Stock reads for the warehouse and for a branch (endpoints 1-2 of the inventory folder)
 * and the supply-request workflow (endpoints 3-6), the hand-written adjustment and the
 * reconciliation pair (endpoints 10-12), and the student claim (endpoint 13). Phase 4
 * adds the two stocking routes, the dispense and the operations log (spec §4, 1-4).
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

    public function adjust(StoreInventoryAdjustmentRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Stock adjustment recorded successfully.',
            'data' => new InventoryAdjustmentResource($this->inventoryService->adjust(
                $request->validated(), $branchId, $request->user()->employee->id
            )),
            // 201 like every other Accountant POST that creates a row: an adjustment is a
            // ledger entry, and the ledger is append-only.
        ], 201);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // The caller's own branch, unlike the two stock reads: this endpoint takes no
        // branch parameter, and an open count is a job standing in front of the person who
        // recorded it rather than a figure other branches watch.
        return response()->json([
            'status' => true,
            'message' => 'Stock discrepancies retrieved successfully.',
            // No pagination sibling: an open count is a shelf somebody is standing at, and
            // a branch has ten catalogue items, not a page of them.
            'data' => InventoryDiscrepancyResource::collection(
                $this->inventoryService->reconciliation($branchId)
            ),
        ], 200);
    }

    public function applyReconciliation(ApplyReconciliationRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $adjusted = $this->inventoryService->applyReconciliation(
            $request->validated(), $branchId, $request->user()->employee->id
        );

        return response()->json([
            'status' => true,
            // The flag decides the wording only — the default itself lives in the service
            // (spec §2.7), so a body with no `apply` key reads as the applied path here
            // for the same reason it takes it there.
            'message' => $request->boolean('apply', true)
                ? 'Stock reconciliation applied successfully.'
                : 'Physical count recorded successfully.',
            'data' => ['adjusted_items_count' => $adjusted],
        ], 200);
    }

    public function claimDeliverable(ClaimDeliverableRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Item handed over to the student successfully.',
            'data' => new StudentDeliverableResource($this->inventoryService->claimDeliverable(
                $id, $request->validated(), $branchId, $request->user()->employee->id
            )),
            // 201 like every other Accountant POST that creates a row — and this one
            // creates two: the handover and the ledger entry behind it.
        ], 201);
    }

    // ---- Phase 4 (endpoints 1-4): stock intake, dispensing, the operations log ----------

    /**
     * `POST /inventory/branch/{branchId}/items`. The location is the URL's — the
     * FormRequest puts it in the payload — and the service refuses a foreign branch with
     * 403 before it writes anything (spec §4.1).
     */
    public function storeItem(StoreInventoryItemRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->stockedItemResponse($request, $branchId);
    }

    /**
     * `POST /inventory/main/items`. The same method behind a URL with no branch segment:
     * the FormRequest sends `branchId` as null and the service resolves the warehouse
     * from `branches.is_main_warehouse`, which only the seeder can set.
     */
    public function storeMainItem(StoreInventoryItemRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->stockedItemResponse($request, $branchId);
    }

    public function dispense(DispenseInventoryRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Item dispensed successfully.',
            'data' => new InventoryOperationResource($this->inventoryService->dispense(
                $request->validated(), $branchId, $request->user()->employee->id
            )),
            // 201 like every other Accountant POST that creates a row — and this one
            // creates up to three: the ledger movement, the operation, and the treasury
            // voucher when money changed hands.
        ], 201);
    }

    public function operations(IndexInventoryOperationsRequest $request, int $branchId): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // $branchId is the branch being READ and is deliberately not compared against the
        // caller's own: spec §4.1 fences mutations, not reads, and the dispensing log is
        // as cross-branch as the two stock reads above it.
        $page = $this->inventoryService->operations(
            $branchId,
            $request->only(['type', 'search']),
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Inventory operations retrieved successfully.',
            'data' => InventoryOperationResource::collection($page->items()),
            // Root-level sibling of `data`, matching the rest of the Accountant API.
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    /**
     * The two stocking endpoints answer identically; only the URL they arrived on differs,
     * and the FormRequest has already turned that difference into `branchId`.
     */
    private function stockedItemResponse(StoreInventoryItemRequest $request, int $branchId): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Stock item added successfully.',
            'data' => new InventoryItemStockResource($this->inventoryService->addStockItem(
                $request->validated(), $branchId, $request->user()->employee->id
            )),
        ], 201);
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
