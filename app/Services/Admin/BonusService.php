<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\BonusServiceInterface;
use App\Models\EmployeeLedger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * Bonuses are commissions (spec §1 decision 6): they are rows in `employee_ledgers`,
 * the same table `StudentFinanceService::creditCollectionCommission()` writes into.
 *
 * Two kinds of row live there and only one is the admin's to edit. A row carrying a
 * `source_type` was computed by a service from a `commission_rule`; rewriting it would
 * let an admin silently restate money the system derived, with no record of the original.
 * A row with no `source_type` was granted by hand here. `index()` returns both, so the
 * screen's totals match the payslip; `update()` and `destroy()` touch only the second.
 */
class BonusService implements BonusServiceInterface
{
    #[Override]
    public function index(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return EmployeeLedger::with(['employee.user', 'creator'])
            ->where('branch_id', $branchId)
            ->orderByDesc('bonus_date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    #[Override]
    public function store(int $branchId, int $employeeId, array $data): EmployeeLedger
    {
        // branch_id set explicitly: BelongsToBranch is read-side only and never
        // populates it on insert.
        return EmployeeLedger::create([
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'amount' => $data['amount'],
            'bonus_date' => $data['date'],
            'description' => $data['reason'],
            'created_by' => $data['createdBy'] ?? null,
            // No source_type. Its absence is what marks this hand-granted.
        ]);
    }

    #[Override]
    public function update(int $branchId, int $id, array $data): EmployeeLedger
    {
        $bonus = $this->ownRow($branchId, $id);
        $this->refuseAutoEarned($bonus);

        $bonus->update([
            'employee_id' => $data['employeeId'],
            'amount' => $data['amount'],
            'bonus_date' => $data['date'],
            'description' => $data['reason'],
        ]);

        return $bonus->fresh(['employee.user', 'creator']);
    }

    #[Override]
    public function destroy(int $branchId, int $id): void
    {
        $bonus = $this->ownRow($branchId, $id);
        $this->refuseAutoEarned($bonus);

        $bonus->delete();
    }

    /**
     * 404 rather than 403 for another branch's row: the caller has no business knowing
     * the id exists.
     */
    private function ownRow(int $branchId, int $id): EmployeeLedger
    {
        return EmployeeLedger::where('branch_id', $branchId)->findOrFail($id);
    }

    private function refuseAutoEarned(EmployeeLedger $bonus): void
    {
        if ($bonus->source_type === null) {
            return;
        }

        throw ValidationException::withMessages([
            'bonusId' => "This is a commission earned automatically from {$bonus->source_type} "
                .'and cannot be edited or deleted here. Reverse the operation that earned it instead.',
        ]);
    }
}
