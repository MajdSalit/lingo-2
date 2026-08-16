<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ConfirmShipmentReceiptRequest;
use App\Http\Requests\Accountant\IndexShipmentsRequest;
use App\Http\Requests\Accountant\StoreShipmentRequest;
use App\Http\Requests\Accountant\UpdateShipmentStatusRequest;
use App\Http\Resources\Accountant\ShipmentReceiptConfirmationResource;
use App\Http\Resources\Accountant\ShipmentResource;
use App\Interfaces\Accountant\ShipmentServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shipping board and the status ladder (endpoints 7-9 of the inventory folder).
 *
 * Which branch may dispatch, receive or cancel a given shipment depends on the row, and a
 * controller in this codebase does not touch Eloquent — so those rules live in
 * ShipmentService and reach the client as AccountantApiException, which renders 403 and
 * 400 in this same envelope.
 *
 * Same shape as CertificateController: the interface is constructor-injected, the
 * caller's branch is derived once, and an account with no employee record is turned away
 * before any service call.
 */
class ShipmentController extends Controller
{
    public function __construct(
        private readonly ShipmentServiceInterface $shipmentService,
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

    public function index(IndexShipmentsRequest $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // The board is deliberately NOT narrowed to the caller's branch: a shipment has
        // two of them, and watching what the warehouse has sent you is the whole point
        // (spec §2.2). A caller who wants only their own passes branchId explicitly.
        $page = $this->shipmentService->list(
            $request->only(['status', 'branchId']),
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Shipments retrieved successfully.',
            'data' => ShipmentResource::collection($page->items()),
            // Root-level sibling of `data`, matching CertificateController and the rest
            // of the Accountant API.
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function store(StoreShipmentRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->shipmentResponse(
            new ShipmentResource($this->shipmentService->create(
                $request->validated(), $branchId, $request->user()->employee->id
            )),
            'Shipment created successfully.',
            201
        );
    }

    public function updateStatus(UpdateShipmentStatusRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return $this->shipmentResponse(
            new ShipmentResource($this->shipmentService->updateStatus(
                $id, $request->validated('status'), $branchId, $request->user()->employee->id
            )),
            'Shipment status updated successfully.'
        );
    }

    /**
     * The receiving branch confirms a waybill by its TRACKING NUMBER (endpoint 24).
     *
     * Separate from updateStatus() above and not a substitute for it: this records an
     * assertion and leaves the shipment's status alone (spec §2.10), so the sender's
     * ladder move and the receiver's confirmation stay two records that can be
     * reconciled rather than one overwriting the other.
     */
    public function confirmReceipt(ConfirmShipmentReceiptRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Shipment receipt confirmed successfully.',
            'data' => new ShipmentReceiptConfirmationResource(
                $this->shipmentService->confirmReceipt(
                    $request->validated(), $branchId, $request->user()->employee->id
                )
            ),
        ], 201);
    }

    /** The resource is built by the caller so no model type reaches this controller. */
    private function shipmentResponse(ShipmentResource $shipment, string $message, int $status = 200): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $shipment,
        ], $status);
    }
}
