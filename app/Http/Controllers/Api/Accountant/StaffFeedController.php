<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\IndexStaffTasksRequest;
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
 * **There is no store action, deliberately** (spec §2.5): the contract has no
 * `POST /tasks` — tasks originate in another role's API — and `staff_notifications` is
 * written by StaffNotifier from inside the operations that detect the condition, never
 * through an endpoint.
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

        $page = $this->staffFeedService->tasks(
            $request->only('status'),
            $branchId,
            $request->integer('per_page', 15)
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
