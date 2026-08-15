<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\UpdateCertificateStatusRequest;
use App\Http\Resources\Accountant\CertificateResource;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function __construct(
        private readonly StudentFinanceServiceInterface $studentFinanceService,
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
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // No branch filter is passed down: student_certificate_requests is branch-scoped
        // by BelongsToBranch, so the list is already this accountant's branch.
        $page = $this->studentFinanceService->certificates(
            $request->only(['status']),
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Certificate requests retrieved successfully.',
            'data' => CertificateResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function updateStatus(UpdateCertificateStatusRequest $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Certificate request updated successfully.',
            'data' => new CertificateResource(
                $this->studentFinanceService->updateCertificateStatus($id, $request->validated('status'))
            ),
        ], 200);
    }
}
