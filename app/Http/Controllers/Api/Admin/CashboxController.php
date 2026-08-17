<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCashboxTransactionRequest;
use App\Http\Requests\Admin\StoreFundHandoverRequest;
use App\Http\Resources\Admin\CashboxTransactionResource;
use App\Interfaces\Admin\CashboxServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Admin "Finanace" cashbox — spec §5.2. Four endpoints, two of them money writes.
 *
 * Routes live in routes/admin.php; none are registered here.
 */
class CashboxController extends Controller
{
    public function __construct(private readonly CashboxServiceInterface $cashbox) {}

    public function index(Request $request): JsonResponse
    {
        $result = $this->cashbox->index(
            $this->branchId($request),
            $this->employeeId($request),
            $request->integer('limit', 10),
        );

        return response()->json([
            'status' => true,
            'message' => 'Cashbox data retrieved successfully.',
            'data' => $this->cashboxPayload($result),
        ]);
    }

    public function storeTransaction(StoreCashboxTransactionRequest $request): JsonResponse
    {
        $log = $this->cashbox->storeTransaction(
            $this->branchId($request),
            $this->employeeId($request),
            $request->validated(),
        );

        return response()->json([
            'status' => true,
            'message' => 'Transaction added successfully.',
            'data' => new CashboxTransactionResource($log),
        ]);
    }

    /**
     * ⚠️ The Postman entry for this endpoint is EMPTY — no body, no response example.
     * Body, direction and response shape are all inferred (spec §8 item 2).
     */
    public function handover(StoreFundHandoverRequest $request): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Funds handed over successfully.',
            'data' => $this->cashbox->handover(
                $this->branchId($request),
                $this->employeeId($request),
                $request->validated(),
            ),
        ]);
    }

    public function accountantCashbox(Request $request): JsonResponse
    {
        $result = $this->cashbox->accountantCashbox(
            $this->branchId($request),
            $request->integer('limit', 10),
        );

        return response()->json([
            'status' => true,
            'message' => 'Cashbox data retrieved successfully.',
            'data' => $this->cashboxPayload($result),
        ]);
    }

    /**
     * Both list endpoints answer with the same envelope, so it is assembled once.
     *
     * `pagination` sits INSIDE `data` alongside `summary` and `items`, matching the
     * payroll list beside it in the same collection.
     *
     * @param  array{summary: array<string, mixed>, paginator: LengthAwarePaginator}  $result
     */
    private function cashboxPayload(array $result): array
    {
        $paginator = $result['paginator'];

        return [
            'summary' => $result['summary'],
            'items' => CashboxTransactionResource::collection($paginator->items()),
            'pagination' => [
                'totalItems' => $paginator->total(),
                'pageSize' => $paginator->perPage(),
                'currentPage' => $paginator->currentPage(),
                'totalPages' => $paginator->lastPage(),
                'nextPageUrl' => $paginator->nextPageUrl(),
            ],
        ];
    }

    /**
     * The InstituteController::branchId() pattern, reused rather than reinvented.
     */
    private function branchId(Request $request): int
    {
        $branchId = $request->user()->employee?->branch_id;

        abort_if($branchId === null, 403, 'Your account is not linked to a branch.');

        return $branchId;
    }

    /** The employee whose name goes on the log row. Same profile, same 403. */
    private function employeeId(Request $request): int
    {
        $employeeId = $request->user()->employee?->id;

        abort_if($employeeId === null, 403, 'Your account is not linked to a branch.');

        return $employeeId;
    }
}
