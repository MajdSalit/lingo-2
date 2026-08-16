<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\IndexDashboardActivitiesRequest;
use App\Http\Requests\Accountant\IndexDashboardOverviewRequest;
use App\Http\Resources\Accountant\DashboardActivityResource;
use App\Interfaces\Accountant\DashboardServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The accountant's landing page (spec §4, endpoints 25-27).
 *
 * Same shape as SystemController: the service is constructor-injected, the caller's
 * branch is derived once, and an account with no employee record is turned away with 403
 * before any service call. Both reads are the caller's own branch (spec §4.1).
 *
 * **`destroyActivity()` deletes nothing.** The route's verb is the contract's, and what it
 * removes is the line's place on this employee's feed (spec §2.8) — `audit_logs` is
 * append-only and stays that way. It answers 200 with the surviving audit id rather than
 * 204, so a client can see exactly which line it hid and confirm the line is still there.
 *
 * The employee id matters here in a way it does not elsewhere in this API: a dismissal is
 * per-person, so both the feed and the dismissal carry it, and an account without an
 * employee row cannot have a feed of its own at all.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardServiceInterface $dashboardService,
    ) {}

    private function noBranchResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized. Your account is not linked to a branch.',
        ], 403);
    }

    /**
     * The branch's headline figures (endpoint 25).
     *
     * ⚠️ The response shape is INFERRED, not contracted (spec §2.9): the v4 description
     * says `AccDashboardContainer.jsx` was never supplied and the shape was read off the
     * View's props. Built to the mock as given, `stats` cards' display strings and all.
     */
    public function overview(IndexDashboardOverviewRequest $request): JsonResponse
    {
        if (! $branchId = $request->user()->employee?->branch_id) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Dashboard overview retrieved successfully.',
            'data' => $this->dashboardService->overview(
                $branchId,
                $request->string('timeframe', 'month')->toString(),
            ),
        ], 200);
    }

    /**
     * Recent operations, minus the ones this employee has dismissed (endpoint 26).
     *
     * ⚠️ Inferred shape, same flag as above.
     */
    public function activities(IndexDashboardActivitiesRequest $request): JsonResponse
    {
        $employee = $request->user()->employee;

        if (! $employee?->branch_id) {
            return $this->noBranchResponse();
        }

        $page = $this->dashboardService->activities(
            $request->only(['action']),
            (int) $employee->branch_id,
            (int) $employee->id,
            $request->integer('per_page', 15),
        );

        return response()->json([
            'status' => true,
            'message' => 'Dashboard activities retrieved successfully.',
            'data' => DashboardActivityResource::collection($page->items()),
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
     * Hide one line from this employee's feed (endpoint 27).
     *
     * The audit line survives — see the class docblock and spec §2.8. The response says so
     * explicitly, because "DELETE returned 200" is otherwise indistinguishable from a
     * record having been destroyed, and this is the one endpoint where that distinction
     * is the entire design.
     */
    public function destroyActivity(Request $request, int $id): JsonResponse
    {
        $employee = $request->user()->employee;

        if (! $employee?->branch_id) {
            return $this->noBranchResponse();
        }

        $dismissal = $this->dashboardService->dismissActivity(
            $id,
            (int) $employee->id,
            (int) $employee->branch_id,
        );

        return response()->json([
            'status' => true,
            'message' => 'Activity dismissed from your dashboard. The audit log entry itself was not deleted.',
            'data' => [
                'dismissal_id' => $dismissal->id,
                'audit_log_id' => $dismissal->audit_log_id,
                'employee_id' => $dismissal->employee_id,
                'dismissed_at' => $dismissal->created_at?->toDateTimeString(),
            ],
        ], 200);
    }
}
