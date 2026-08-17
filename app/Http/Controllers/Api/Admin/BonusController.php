<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreBonusRequest;
use App\Http\Requests\Admin\UpdateBonusRequest;
use App\Http\Resources\Admin\BonusResource;
use App\Interfaces\Admin\BonusServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The four Bonuses endpoints of the Admin "Finanace" contract (spec §5.6).
 *
 * Bonuses are rows in `employee_ledgers`. The list returns hand-granted and
 * auto-earned rows alike so the totals match payroll; editBonus and deleteBonus
 * refuse any row carrying a `source_type` (spec §1 decision 7).
 */
class BonusController extends Controller
{
    public function __construct(private BonusServiceInterface $bonuses) {}

    public function index(Request $request): JsonResponse
    {
        $bonuses = $this->bonuses->index($this->branchId($request), $request->integer('limit', 10));

        return response()->json([
            'status' => true,
            'message' => 'Bonuses retrieved successfully.',
            'data' => [
                'items' => BonusResource::collection($bonuses->items()),
                'pagination' => [
                    'totalItems' => $bonuses->total(),
                    'pageSize' => $bonuses->perPage(),
                    'currentPage' => $bonuses->currentPage(),
                    'totalPages' => $bonuses->lastPage(),
                    'nextPageUrl' => $bonuses->nextPageUrl(),
                ],
            ],
        ]);
    }

    public function store(StoreBonusRequest $request): JsonResponse
    {
        $bonus = $this->bonuses->store(
            $this->branchId($request),
            $request->integer('employeeId'),
            $request->validated() + ['createdBy' => $request->user()->employee?->id],
        );

        return response()->json([
            'status' => true,
            'message' => 'Bonus added successfully.',
            'data' => new BonusResource($bonus->load('employee.user')),
        ]);
    }

    public function update(UpdateBonusRequest $request, int $id): JsonResponse
    {
        $bonus = $this->bonuses->update($this->branchId($request), $id, $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Bonus updated successfully.',
            'data' => new BonusResource($bonus),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->bonuses->destroy($this->branchId($request), $id);

        return response()->json([
            'status' => true,
            'message' => 'Bonus deleted successfully.',
            'data' => ['bonusId' => $id],
        ]);
    }

    /**
     * The InstituteController::branchId() pattern, reused rather than reinvented.
     * `users` has no branch_id — the branch comes from the employee profile.
     */
    private function branchId(Request $request): int
    {
        $branchId = $request->user()->employee?->branch_id;

        abort_if($branchId === null, 403, 'Your account is not linked to a branch.');

        return $branchId;
    }
}
