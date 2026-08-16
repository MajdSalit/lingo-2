<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ReverseTreasuryTransactionRequest;
use App\Http\Requests\Accountant\StoreTreasuryClosureRequest;
use App\Http\Requests\Accountant\StoreTreasuryTransactionRequest;
use App\Http\Requests\Accountant\VerifyTreasuryClosureRequest;
use App\Http\Resources\Accountant\TreasuryClosureResource;
use App\Http\Resources\Accountant\TreasuryTransactionResource;
use App\Http\Resources\Accountant\UsdBanknoteSerialResource;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TreasuryController extends Controller
{
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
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

        $filters = $request->only(['date', 'type', 'search']);
        $page = $this->treasuryService->transactions($branchId, $filters, $request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'message' => 'Treasury transactions retrieved successfully.',
            'data' => [
                'transactions' => TreasuryTransactionResource::collection($page->items()),
                'stats' => $this->treasuryService->dailyStats(
                    $branchId, $filters['date'] ?? now()->toDateString()
                ),
            ],
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function store(StoreTreasuryTransactionRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Treasury voucher recorded successfully.',
            'data' => new TreasuryTransactionResource(
                $this->treasuryService->record(
                    $branchId, $request->user()->employee->id, $request->validated()
                )
            ),
        ], 201);
    }

    /**
     * Editing a posted voucher is refused by policy — corrections go through a
     * reversing entry so the ledger keeps both sides of the mistake.
     */
    public function update(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Editing a treasury voucher is not permitted. Use a reversing entry instead.',
        ], 403);
    }

    public function reverse(ReverseTreasuryTransactionRequest $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Transaction reversed successfully.',
            'data' => new TreasuryTransactionResource(
                $this->treasuryService->reverse(
                    $id, $request->user()->employee->id, $request->validated()['reversal_reason']
                )
            ),
        ], 200);
    }

    public function close(StoreTreasuryClosureRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Treasury closed successfully.',
            'data' => new TreasuryClosureResource(
                $this->treasuryService->close(
                    $branchId, $request->user()->employee->id, $request->validated()
                )
            ),
        ], 201);
    }

    /**
     * 200, not 201: the count creates nothing. Every other POST in this controller ends
     * in a row, and answering 201 here would tell a caller a closure had been recorded
     * when the drawer is still open.
     */
    public function verifyClosure(VerifyTreasuryClosureRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $result = $this->treasuryService->verifyClosure(
            (float) $request->validated()['countedUSD'], $branchId
        );

        return response()->json([
            'status' => true,
            'message' => $result['result'] === 'matched'
                ? 'The counted cash matches the system balance.'
                : 'The counted cash does not match the system balance.',
            'data' => $result,
        ], 200);
    }

    public function serials(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->treasuryService->serials(
            $branchId, $request->only(['serial_number', 'student_id']), $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'USD banknote serials retrieved successfully.',
            'data' => UsdBanknoteSerialResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
