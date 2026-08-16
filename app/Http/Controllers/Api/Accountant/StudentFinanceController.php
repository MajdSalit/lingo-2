<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\IndexStudentFinesRequest;
use App\Http\Requests\Accountant\PayStudentFineRequest;
use App\Http\Requests\Accountant\RecordAttendanceRequest;
use App\Http\Requests\Accountant\StoreAccountantStudentRequest;
use App\Http\Requests\Accountant\StoreStudentAdjustmentRequest;
use App\Http\Requests\Accountant\StoreStudentPaymentRequest;
use App\Http\Requests\Accountant\WithdrawStudentRequest;
use App\Http\Resources\Accountant\StudentDuesResource;
use App\Http\Resources\Accountant\StudentFineResource;
use App\Http\Resources\Accountant\StudentPaymentResource;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentFinanceController extends Controller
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

        // No branch filter is passed down: student_course is branch-scoped by
        // BelongsToBranch, so the list is already this accountant's branch.
        $page = $this->studentFinanceService->dues(
            $request->only(['search', 'language_id', 'status']),
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Student dues retrieved successfully.',
            'data' => StudentDuesResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function store(StoreAccountantStudentRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $student = $this->studentFinanceService->register(
            $branchId, $request->user()->employee->id, $request->validated()
        );

        return response()->json([
            'status' => true,
            'message' => 'Student registered successfully.',
            'data' => [
                'id' => $student->id,
                'student_code' => $student->student_code,
                'student_name' => trim("{$student->user->first_name} {$student->user->last_name}"),
                'phone' => $student->user->phone_number,
                'email' => $student->user->email,
            ],
        ], 201);
    }

    public function payment(StoreStudentPaymentRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Payment recorded successfully.',
            'data' => new StudentPaymentResource(
                $this->studentFinanceService->recordPayment(
                    $id, $branchId, $request->user()->employee->id, $request->validated()
                )
            ),
        ], 201);
    }

    public function adjustment(StoreStudentAdjustmentRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $log = $this->studentFinanceService->adjust(
            $id, $branchId, $request->user()->employee->id, $request->validated()
        );

        return response()->json([
            'status' => true,
            'message' => 'Adjustment applied successfully.',
            'data' => [
                'id' => $log->id,
                'student_id' => $id,
                'type' => $request->validated('type'),
                'amount_syp_new' => (float) $request->validated('amount_syp_new'),
                'reason' => $log->description,
            ],
        ], 201);
    }

    public function statement(Request $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // statement() returns a plain array already shaped to the contract, so it goes
        // straight into `data` with no Resource.
        return response()->json([
            'status' => true,
            'message' => 'Student statement retrieved successfully.',
            'data' => $this->studentFinanceService->statement($id),
        ], 200);
    }

    public function receipt(Request $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Receipt retrieved successfully.',
            'data' => $this->studentFinanceService->receipt($id),
        ], 200);
    }

    public function attendance(RecordAttendanceRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $result = $this->studentFinanceService->recordAttendance(
            $request->integer('reservation_id'), $branchId
        );

        // 200 when the student is admitted, 403 when they are turned away — but the SAME
        // data payload either way, so the refusal screen at the door can show the balance
        // that caused it without a second round trip.
        return response()->json([
            'status' => $result['is_allowed'],
            'message' => $result['reason'] ?? 'Attendance recorded successfully.',
            'data' => $result,
        ], $result['is_allowed'] ? 200 : 403);
    }

    public function withdraw(WithdrawStudentRequest $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $enrolment = $this->studentFinanceService->withdraw($id, $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Student withdrawn successfully.',
            'data' => [
                'student_id' => $enrolment->student_id,
                'course_id' => $enrolment->course_id,
                'withdrawn_at' => $enrolment->withdrawn_at?->toDateTimeString(),
                'withdrawal_reason' => $enrolment->withdrawal_reason,
                // Flat zero, by policy: withdrawing refunds nothing, and the frozen
                // balance is read from the statement rather than from here.
                'refund_amount_syp_new' => 0,
            ],
        ], 200);
    }
    // ---- Phase 4 (endpoints 6-8): the dues header, the fines list, the fine payment ----

    /**
     * `GET /financials/students/summary`. The caller's own branch (spec §4.1) — the
     * header belongs to the list underneath it, and that list is branch-scoped.
     */
    public function summary(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        // summary() returns a plain array already shaped to the contract, so it goes
        // straight into `data` with no Resource — statement() does the same.
        return response()->json([
            'status' => true,
            'message' => 'Student financial summary retrieved successfully.',
            'data' => $this->studentFinanceService->summary($branchId),
        ], 200);
    }

    public function fines(IndexStudentFinesRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->studentFinanceService->fines(
            $request->only(['status', 'search']),
            $branchId,
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Student fines retrieved successfully.',
            'data' => StudentFineResource::collection($page->items()),
            // Root-level sibling of `data`, matching the rest of the Accountant API.
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function payFine(PayStudentFineRequest $request, int $id): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Fine payment recorded successfully.',
            'data' => new StudentFineResource($this->studentFinanceService->payFine(
                $id, $request->validated(), $branchId, $request->user()->employee->id
            )),
            // 201 like every other Accountant POST that creates a row — this one creates
            // the treasury voucher, and may create a commission ledger line with it.
        ], 201);
    }
}
