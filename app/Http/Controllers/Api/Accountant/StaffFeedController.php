<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\IndexStaffTasksRequest;
use App\Http\Requests\Accountant\StoreStaffNotificationRequest;
use App\Http\Requests\Accountant\StoreStaffTaskRequest;
use App\Http\Requests\Accountant\UpdateStaffTaskStatusRequest;
use App\Http\Resources\Accountant\StaffNotificationResource;
use App\Http\Resources\Accountant\StaffTaskResource;
use App\Interfaces\Accountant\StaffFeedServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The accountant's inbox: the generated notification feed and the tasks somebody else
 * assigned them (endpoints 5-7 of the system folder).
 *
 * **Phase 4 gave the inbox a write side** (spec §2.1): v4 makes the accountant a sender,
 * so `POST /tasks` and `POST /notifications` exist now, and `PUT /notifications/{id}/read`
 * performs the write `read_at` was built for in Phase 3. The two GENERATED notification
 * types are still StaffNotifier's, written from inside the operations that detect them.
 *
 * Same shape as SystemController: the interface is constructor-injected, the caller's
 * branch is derived once, and an account with no employee record is turned away with 403
 * before any service call. The branch reaches the service as an argument rather than a
 * global scope, because neither model uses BelongsToBranch (spec §4.1) — and the
 * foreign-branch refusal on the write is raised by the service, which is where the row it
 * depends on is visible.
 */
class StaffFeedController extends Controller
{
    public function __construct(
        private readonly StaffFeedServiceInterface $staffFeedService,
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

    public function notifications(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->staffFeedService->notifications($branchId, $request->integer('per_page', 15));

        return $this->page(
            'Notifications retrieved successfully.',
            StaffNotificationResource::collection($page->items()),
            $page
        );
    }

    public function tasks(IndexStaffTasksRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // The employee id is passed for `direction=sent`, which filters by sender rather
        // than by branch (spec §2.1). Absent direction still means the branch's inbox —
        // three phases of clients depend on that default.
        $page = $this->staffFeedService->tasks(
            $request->only(['status', 'direction']),
            $branchId,
            $request->integer('per_page', 15),
            $request->user()->employee?->id
        );

        return $this->page(
            'Tasks retrieved successfully.',
            StaffTaskResource::collection($page->items()),
            $page
        );
    }

    public function updateTaskStatus(UpdateStaffTaskStatusRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Task status updated successfully.',
            'data' => new StaffTaskResource(
                $this->staffFeedService->updateTaskStatus($id, $request->validated('status'), $branchId)
            ),
        ], 200);
    }

    public function markNotificationRead(Request $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Notification marked as read.',
            'data' => new StaffNotificationResource(
                $this->staffFeedService->markNotificationRead($id, $branchId)
            ),
        ], 200);
    }

    public function storeNotification(StoreStaffNotificationRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Notification sent successfully.',
            'data' => new StaffNotificationResource(
                $this->staffFeedService->createNotification(
                    $request->validated(), $branchId, $request->user()->employee->id
                )
            ),
        ], 201);
    }

    public function storeTask(StoreStaffTaskRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Task created successfully.',
            'data' => new StaffTaskResource(
                $this->staffFeedService->createTask(
                    $request->validated(), $branchId, $request->user()->employee->id
                )
            ),
        ], 201);
    }

    /**
     * The two reads share an envelope, with `pagination` a root-level sibling of `data` —
     * matching SystemController and the rest of the Accountant API. The collection is
     * built by the caller so no model type reaches this controller.
     */
    private function page(string $message, AnonymousResourceCollection $data, LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $data,
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
