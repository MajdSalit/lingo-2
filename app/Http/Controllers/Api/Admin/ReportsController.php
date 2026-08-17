<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GetInventoryReportsRequest;
use App\Http\Resources\Admin\FinancialReportResource;
use App\Http\Resources\Admin\InventoryReportResource;
use App\Interfaces\Admin\ReportsServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Reports folder of the Admin "Finanace" contract (spec §5.3).
 *
 * The three reads of task 6 are implemented. The six announcement and complaint
 * methods below are still the 501 scaffold and are task 7's — they deliberately do not
 * touch the service, because ReportsServiceInterface does not declare them yet.
 *
 * Every figure is SYP-new, overriding the contract's USD (spec §1 decision 9).
 */
class ReportsController extends Controller
{
    public function __construct(private ReportsServiceInterface $reports) {}

    public function overview(Request $request): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Reports overview retrieved successfully.',
            'data' => $this->reports->overview($this->branchId($request)),
        ]);
    }

    public function financial(Request $request): JsonResponse
    {
        $reports = $this->reports->financial($this->branchId($request), $request->integer('limit', 10));

        return response()->json([
            'status' => true,
            'message' => 'Financial reports retrieved successfully.',
            'data' => [
                'items' => FinancialReportResource::collection($reports->items()),
                'pagination' => $this->pagination($reports),
            ],
        ]);
    }

    public function inventory(GetInventoryReportsRequest $request): JsonResponse
    {
        $filter = $request->filter();

        $reports = $this->reports->inventory(
            $this->branchId($request),
            $filter,
            $request->integer('limit', 10),
        );

        return response()->json([
            'status' => true,
            'message' => 'Inventory reports retrieved successfully.',
            'data' => [
                // Echoed back so the screen can show which window it is reading, and so
                // a defaulted request is self-describing.
                'filter' => $filter,
                'items' => InventoryReportResource::collection($reports->items()),
                'pagination' => $this->pagination($reports),
            ],
        ]);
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

    private function pagination(LengthAwarePaginator $paginator): array
    {
        return [
            'totalItems' => $paginator->total(),
            'pageSize' => $paginator->perPage(),
            'currentPage' => $paginator->currentPage(),
            'totalPages' => $paginator->lastPage(),
            'nextPageUrl' => $paginator->nextPageUrl(),
        ];
    }

    /**
     * The InstituteController::branchId() pattern, reused rather than reinvented.
     * `users` has no branch_id — the branch comes from the employee profile.
     */
    private function branchId(Request $request): int
    {
        $branchId = $request->user()->employee?->branch_id;

        abort_if($branchId === null, 403, 'Your account is not linked to a branch.');

        return $branchId;
    }
}
