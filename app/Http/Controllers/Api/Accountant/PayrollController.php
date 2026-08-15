<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Accountant\ConsolidatedPayrollResource;
use App\Http\Resources\Accountant\DeductionLogResource;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollController extends Controller
{
    public function __construct(
        private readonly AccountantPayrollServiceInterface $payrollService,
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

    /** The month defaults to the current one, which is what the sheet opens on. */
    private function period(Request $request): array
    {
        return [
            $request->integer('month', (int) now()->month),
            $request->integer('year', (int) now()->year),
        ];
    }

    public function consolidated(Request $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->period($request);

        return response()->json([
            'status' => true,
            'message' => 'Consolidated payroll sheet retrieved successfully.',
            'data' => new ConsolidatedPayrollResource($this->payrollService->consolidated($month, $year)),
        ], 200);
    }

    public function submit(Request $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->period($request);

        $moved = $this->payrollService->submitForApproval($month, $year);

        return response()->json([
            'status' => true,
            'message' => 'Payroll sheet submitted for approval successfully.',
            'data' => [
                'submitted_count' => $moved,
                // Read back so the caller sees the sheet's new standing, not just a count.
                'sheet' => new ConsolidatedPayrollResource($this->payrollService->consolidated($month, $year)),
            ],
        ], 200);
    }

    public function deductions(Request $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->payrollService->deductionsLog(
            $request->only(['employee_id']), $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Payroll deductions log retrieved successfully.',
            'data' => DeductionLogResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
