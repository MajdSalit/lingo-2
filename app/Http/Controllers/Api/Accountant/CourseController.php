<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\StoreCourseBatchRequest;
use App\Http\Resources\Accountant\CourseBatchResource;
use App\Http\Resources\Accountant\CourseResource;
use App\Interfaces\Accountant\CourseBatchServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Courses, cohorts and the contract PDF (endpoints 1-3 of the courses folder).
 *
 * Same shape as InventoryController: the interface is constructor-injected, the caller's
 * branch is derived once, and an account with no employee record is turned away with 403
 * before any service call.
 *
 * The branch rule on `storeBatch` is NOT checked here — a controller in this codebase does
 * not touch Eloquent, and "the batch belongs to your branch" is a rule the service already
 * has to hold for direct callers. It raises AccountantApiException, which renders 403 in
 * this same envelope.
 */
class CourseController extends Controller
{
    public function __construct(
        private readonly CourseBatchServiceInterface $courseService,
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

    public function index(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $result = $this->courseService->courses($branchId);

        return response()->json([
            'status' => true,
            'message' => 'Courses retrieved successfully.',
            // No pagination sibling here, unlike the rest of the API: this returns one
            // branch's whole catalogue, and the stats are only true of the full set.
            // Spec §5's cache key has no page in it for the same reason.
            'data' => [
                'stats' => $result['stats'],
                'courses' => CourseResource::collection($result['courses']),
            ],
        ], 200);
    }

    public function storeBatch(StoreCourseBatchRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            // The contract's success message is تم توليد جدول الجلسات بنجاح — "the
            // session schedule was generated successfully" — carried over in English, as
            // every other success message in this API is. The Arabic strings this project
            // keeps verbatim are the contract's ERROR bodies, which a frontend matches on.
            'message' => 'Session schedule generated successfully.',
            'data' => new CourseBatchResource($this->courseService->createBatch(
                $request->validated(), $branchId, $request->user()->employee->id
            )),
        ], 201);
    }

    public function contractPdf(Request $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // $id is the course being printed, and it is deliberately not compared against
        // the caller's branch: §4.1 fences GET /courses and says nothing about this one,
        // the same treatment the cross-branch reads get.
        return response()->json([
            'status' => true,
            'message' => 'Course contract generated successfully.',
            'data' => $this->courseService->contractPdf($id),
        ], 200);
    }
}
