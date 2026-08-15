<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ActionPayrollAdvanceRequest;
use App\Http\Requests\Accountant\StoreInstructorPayoutRequest;
use App\Http\Requests\Accountant\StorePayrollAdvanceRequest;
use App\Http\Resources\Accountant\ConsolidatedPayrollResource;
use App\Http\Resources\Accountant\DeductionLogResource;
use App\Http\Resources\Accountant\PayrollAdvanceResource;
use App\Http\Resources\Accountant\TreasuryTransactionResource;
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

    public function payout(StoreInstructorPayoutRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $log = $this->payrollService->payout(
            $id, $branchId, $request->user()->employee->id, $request->validated()
        );

        return response()->json([
            'status' => true,
            'message' => 'Instructor payout recorded successfully.',
            'data' => new TreasuryTransactionResource($log),
        ], 201);
    }

    public function timesheet(Request $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // The sheet opens on the current month when no window is asked for.
        $validated = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Instructor timesheet retrieved successfully.',
            'data' => $this->payrollService->timesheet(
                $id,
                $validated['start_date'] ?? now()->startOfMonth()->toDateString(),
                $validated['end_date'] ?? now()->endOfMonth()->toDateString(),
            ),
        ], 200);
    }

    public function storeAdvance(StorePayrollAdvanceRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $advance = $this->payrollService->requestAdvance(
            $branchId, $request->user()->employee->id, $request->validated()
        );

        return response()->json([
            'status' => true,
            'message' => 'Payroll advance requested successfully.',
            'data' => new PayrollAdvanceResource($advance),
        ], 201);
    }

    public function actionAdvance(ActionPayrollAdvanceRequest $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $advance = $this->payrollService->actionAdvance(
            $id, $request->user()->employee->id, $request->validated()['action']
        );

        return response()->json([
            'status' => true,
            'message' => 'Payroll advance actioned successfully.',
            'data' => new PayrollAdvanceResource($advance),
        ], 200);
    }
}
