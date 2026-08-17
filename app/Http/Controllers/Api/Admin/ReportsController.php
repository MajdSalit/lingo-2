<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GetInventoryReportsRequest;
use App\Http\Requests\Admin\ResolveComplaintRequest;
use App\Http\Requests\Admin\StoreAnnouncementRequest;
use App\Http\Requests\Admin\UpdateAnnouncementRequest;
use App\Http\Resources\Admin\AnnouncementResource;
use App\Http\Resources\Admin\ComplaintResource;
use App\Http\Resources\Admin\FinancialReportResource;
use App\Http\Resources\Admin\InventoryReportResource;
use App\Interfaces\Admin\ReportsServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Reports folder of the Admin "Finanace" contract (spec §5.3).
 *
 * Three computed reads, complaint triage and announcement CRUD: one controller because
 * the Postman folder groups them (spec §4.1).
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
        $complaints = $this->reports->complaints($this->branchId($request), $request->integer('limit', 10));

        return response()->json([
            'status' => true,
            'message' => 'Complaints retrieved successfully.',
            'data' => [
                'items' => ComplaintResource::collection($complaints->items()),
                'pagination' => $this->pagination($complaints),
            ],
        ]);
    }

    public function resolveComplaint(ResolveComplaintRequest $request, int $id): JsonResponse
    {
        $complaint = $this->reports->resolveComplaint(
            $this->branchId($request),
            $id,
            $request->string('status')->toString(),
            // resolved_by constrains `employees`; branchId() has already refused a caller
            // with no employee profile, so this is never null by the time it is read.
            (int) $request->user()->employee?->id,
        );

        return response()->json([
            'status' => true,
            // Verbatim from the contract, lowercase status and all.
            'message' => 'Complaint status updated to '.strtolower($request->string('status')->toString()).'.',
            'data' => new ComplaintResource($complaint),
        ]);
    }

    public function announcements(Request $request): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Announcements retrieved successfully.',
            // No pagination block. The contract's example carries `items` and nothing
            // else, and that is honoured rather than normalised (spec §5.3).
            'data' => [
                'items' => AnnouncementResource::collection(
                    $this->reports->announcements($this->branchId($request))
                ),
            ],
        ]);
    }

    public function storeAnnouncement(StoreAnnouncementRequest $request): JsonResponse
    {
        $announcement = $this->reports->storeAnnouncement(
            $this->branchId($request),
            // admin_id constrains `users`, not `employees` — the user's id, not the
            // employee's.
            $request->user()->id,
            $request->validated(),
        );

        return response()->json([
            'status' => true,
            'message' => 'Announcement added successfully.',
            'data' => new AnnouncementResource($announcement),
        ]);
    }

    public function updateAnnouncement(UpdateAnnouncementRequest $request, int $id): JsonResponse
    {
        $announcement = $this->reports->updateAnnouncement(
            $this->branchId($request),
            $id,
            $request->validated(),
        );

        return response()->json([
            'status' => true,
            'message' => 'Announcement updated successfully.',
            'data' => new AnnouncementResource($announcement),
        ]);
    }

    public function deleteAnnouncement(Request $request, int $id): JsonResponse
    {
        $this->reports->deleteAnnouncement($this->branchId($request), $id);

        return response()->json([
            'status' => true,
            'message' => 'Announcement deleted successfully.',
            'data' => ['announcementId' => $id],
        ]);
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
