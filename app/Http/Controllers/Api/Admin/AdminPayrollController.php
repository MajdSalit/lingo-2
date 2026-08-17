<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GetAdminPayrollRequest;
use App\Http\Requests\Admin\GetPayrollDetailsRequest;
use App\Http\Resources\Admin\PayrollLineResource;
use App\Interfaces\Admin\AdminPayrollServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin payroll — the four endpoints of spec §5.1.
 *
 * Touches no Eloquent: every figure comes from AdminPayrollServiceInterface, and the two
 * POSTs reach the Accountant's payroll_periods ladder through it rather than
 * reimplementing "approved" a second time (spec §4.2).
 *
 * The `pagination` block is nested INSIDE `data`, beside `items` and `totals`, because
 * the collection's own example puts it there.
 */
class AdminPayrollController extends Controller
{
    public function __construct(private AdminPayrollServiceInterface $payrolls) {}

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

    public function index(GetAdminPayrollRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $month = (string) $request->validated('month');
        $role = (string) $request->validated('role');

        $result = $this->payrolls->index(
            $branchId, $month, $role, (int) $request->validated('limit', 10)
        );

        $paginator = $result['paginator'];

        return response()->json([
            'status' => true,
            'message' => 'Payroll summary retrieved successfully.',
            'data' => [
                // Echoed back exactly as sent, so the caller can tell which month answered.
                'period' => $month,
                'role' => $role,
                'items' => PayrollLineResource::collection($result['items'])->resolve($request),
                'totals' => $result['totals'],
                'pagination' => [
                    'totalItems' => $paginator->total(),
                    'pageSize' => $paginator->perPage(),
                    'currentPage' => $paginator->currentPage(),
                    'totalPages' => $paginator->lastPage(),
                    'nextPageUrl' => $paginator->nextPageUrl(),
                ],
            ],
        ], 200);
    }

    public function details(GetPayrollDetailsRequest $request, int $teacherId): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $details = $this->payrolls->details(
            $branchId, $teacherId, (string) $request->validated('month')
        );

        return response()->json([
            'status' => true,
            'message' => 'Payroll details retrieved successfully.',
            'data' => (new PayrollLineResource($details))->resolve($request),
        ], 200);
    }

    public function approve(Request $request, int $reportId): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $result = $this->payrolls->approve($branchId, $reportId, $request->user()->employee->id);

        return response()->json([
            'status' => true,
            // The contract interpolates the month: "Payroll report for August 2026
            // approved successfully."
            'message' => "Payroll report for {$result['monthName']} {$result['year']} approved successfully.",
            'data' => [
                'reportId' => $result['reportId'],
                'month' => $result['month'],
                'year' => $result['year'],
                'status' => $result['status'],
                'approvedAt' => $result['approvedAt'],
            ],
        ], 200);
    }

    public function confirmFunds(Request $request, int $reportId): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Payroll fund confirmed successfully.',
            'data' => $this->payrolls->confirmFunds($branchId, $reportId, $request->user()->employee->id),
        ], 200);
    }
}
