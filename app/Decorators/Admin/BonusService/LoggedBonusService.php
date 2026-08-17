<?php

namespace App\Decorators\Admin\BonusService;

use App\Interfaces\Admin\BonusServiceInterface;
use App\Models\EmployeeLedger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * Logged(Base) over the bonus ledger — no cache (spec §4.5). The list feeds payroll
 * totals, and an hour-old ledger reconciles against nothing.
 *
 * All three writes log the ledger row and the branch. Amounts and reasons stay out: the
 * reason is free text an employee wrote, and the amount is on the row already.
 */
class LoggedBonusService implements BonusServiceInterface
{
    public function __construct(private BonusServiceInterface $innerService) {}

    public function index(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->innerService->index($branchId, $perPage);
    }

    /** `$employeeId` is the RECIPIENT of the bonus, not the admin granting it. */
    public function store(int $branchId, int $employeeId, array $data): EmployeeLedger
    {
        try {
            $ledger = $this->innerService->store($branchId, $employeeId, $data);
            Log::info("[BonusService] Bonus ledger row #{$ledger->id} granted to employee {$employeeId} at Branch ID: {$branchId}");

            return $ledger;
        } catch (\Exception $e) {
            Log::error("[BonusService] FAILED to grant a bonus at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function update(int $branchId, int $id, array $data): EmployeeLedger
    {
        try {
            $ledger = $this->innerService->update($branchId, $id, $data);
            Log::info("[BonusService] Bonus ledger row #{$id} edited at Branch ID: {$branchId}");

            return $ledger;
        } catch (\Exception $e) {
            // The 422 guard over an auto-earned commission row lands here.
            Log::error("[BonusService] FAILED to edit bonus ledger row #{$id} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function destroy(int $branchId, int $id): void
    {
        try {
            $this->innerService->destroy($branchId, $id);
            Log::info("[BonusService] Bonus ledger row #{$id} withdrawn at Branch ID: {$branchId}");
        } catch (\Exception $e) {
            Log::error("[BonusService] FAILED to withdraw bonus ledger row #{$id} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
