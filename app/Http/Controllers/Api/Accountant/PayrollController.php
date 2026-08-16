<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ActionPayrollAdvanceRequest;
use App\Http\Requests\Accountant\PayPayrollRecordRequest;
use App\Http\Requests\Accountant\RecordPayrollFundsTransferRequest;
use App\Http\Requests\Accountant\RejectPayrollPeriodRequest;
use App\Http\Requests\Accountant\RequestPayrollFundsRequest;
use App\Http\Requests\Accountant\StoreInstructorPayoutRequest;
use App\Http\Requests\Accountant\StorePayrollAdvanceRequest;
use App\Http\Requests\Accountant\UpdatePayrollRecordRequest;
use App\Http\Resources\Accountant\ConsolidatedPayrollResource;
use App\Http\Resources\Accountant\DeductionLogResource;
use App\Http\Resources\Accountant\PayrollAdvanceResource;
use App\Http\Resources\Accountant\PayrollPeriodResource;
use App\Http\Resources\Accountant\PayrollRecordResource;
use App\Http\Resources\Accountant\TreasuryTransactionResource;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->period($request);

        // The branch and the employee are what open the period row the approval ladder
        // runs on (spec §2.6) and the only thing that ever fills submitted_by. Both are
        // known here: branchId() above already refused an account with no branch.
        $moved = $this->payrollService->submitForApproval(
            $month, $year, $branchId, $request->user()->employee->id
        );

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

    // ---- Phase 4: the approval ladder (spec §4, endpoints 12-16) ------------------------

    /**
     * `{period}` is the project's existing `M-Y` form — `Aug-2026` — parsed the way every
     * other piece of payroll code parses it. payroll_periods stores month and year as
     * separate columns (they are queried by range and ordered chronologically, and
     * 'Aug-2026' sorts alphabetically), so the string is split here and never stored.
     *
     * @return array{0: int, 1: int} [month, year]
     */
    private function parsePeriod(string $period): array
    {
        try {
            $date = Carbon::createFromFormat('M-Y', $period);
        } catch (\Throwable) {
            $date = false;
        }

        if (! $date) {
            throw ValidationException::withMessages([
                'period' => "'{$period}' is not a payroll period. Use the M-Y form, for example Aug-2026.",
            ]);
        }

        return [(int) $date->month, (int) $date->year];
    }

    public function approve(Request $request, string $period): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->parsePeriod($period);

        return response()->json([
            'status' => true,
            'message' => 'Payroll period approved successfully.',
            'data' => new PayrollPeriodResource($this->payrollService->approvePeriod(
                $month, $year, $branchId, $request->user()->employee->id
            )),
        ], 200);
    }

    public function reject(RejectPayrollPeriodRequest $request, string $period): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->parsePeriod($period);

        return response()->json([
            'status' => true,
            'message' => 'Payroll period rejected successfully.',
            'data' => new PayrollPeriodResource($this->payrollService->rejectPeriod(
                $month, $year, $branchId, $request->user()->employee->id,
                $request->validated()['reason']
            )),
        ], 200);
    }

    public function requestFunds(RequestPayrollFundsRequest $request, string $period): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->parsePeriod($period);
        $amount = $request->validated()['amountSypNew'] ?? null;

        return response()->json([
            'status' => true,
            'message' => 'Payroll funds requested successfully.',
            'data' => new PayrollPeriodResource($this->payrollService->requestFunds(
                $month, $year, $branchId, $request->user()->employee->id,
                $amount === null ? null : (float) $amount
            )),
        ], 201);
    }

    public function fundsTransfer(RecordPayrollFundsTransferRequest $request, string $period): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->parsePeriod($period);

        return response()->json([
            'status' => true,
            'message' => 'Payroll funds transfer recorded successfully.',
            'data' => new PayrollPeriodResource($this->payrollService->recordFundsTransfer(
                $month, $year, $branchId, $request->user()->employee->id,
                (float) $request->validated()['amountSypNew']
            )),
        ], 201);
    }

    public function confirmFunds(Request $request, string $period): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        [$month, $year] = $this->parsePeriod($period);

        return response()->json([
            'status' => true,
            'message' => 'Payroll funds receipt confirmed successfully.',
            'data' => new PayrollPeriodResource($this->payrollService->confirmFunds(
                $month, $year, $branchId, $request->user()->employee->id
            )),
        ], 200);
    }

    // ---- Phase 4: the two per-record operations (endpoints 17-18) -----------------------

    /**
     * `{id}` is the composite id of spec §2.7 — `EMP-12` or `TCH-12` — so it is typed
     * string here, not int. Route model binding would coerce a bare integer and pick the
     * wrong person's payslip half the time; the service refuses one outright.
     */
    public function updateRecord(UpdatePayrollRecordRequest $request, string $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Payroll record updated successfully.',
            'data' => new PayrollRecordResource($this->payrollService->updateRecord(
                $id, $request->validated(), $branchId, $request->user()->employee->id
            )),
        ], 200);
    }

    public function payRecord(PayPayrollRecordRequest $request, string $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Salary paid successfully.',
            'data' => new PayrollRecordResource($this->payrollService->payRecord(
                $id, $request->validated(), $branchId, $request->user()->employee->id
            )),
            // 201 like every other Accountant POST that creates a row — this one creates
            // the treasury voucher the salary left the drawer on.
        ], 201);
    }
}
