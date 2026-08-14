<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\StoreAccountantStudentRequest;
use App\Http\Requests\Accountant\StoreStudentAdjustmentRequest;
use App\Http\Requests\Accountant\StoreStudentPaymentRequest;
use App\Http\Resources\Accountant\StudentDuesResource;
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
}
