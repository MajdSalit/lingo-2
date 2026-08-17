<?php

namespace App\Decorators\Admin\CashboxService;

use App\Interfaces\Admin\CashboxServiceInterface;
use App\Models\AdminTreasuryLog;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * Logged(Base) over the admin cashbox — no cache layer at all (spec §4.5): a stale
 * balance is a money bug, not a slow page.
 *
 * Both writes move a drawer, so both log the affected treasury row and the resulting log
 * id. Amounts stay out of the log line.
 */
class LoggedCashboxService implements CashboxServiceInterface
{
    public function __construct(private CashboxServiceInterface $innerService) {}

    /** @return array{summary: array<string, mixed>, paginator: LengthAwarePaginator} */
    public function index(int $branchId, int $employeeId, int $perPage = 10): array
    {
        return $this->innerService->index($branchId, $employeeId, $perPage);
    }

    public function storeTransaction(int $branchId, int $employeeId, array $data): AdminTreasuryLog
    {
        try {
            $log = $this->innerService->storeTransaction($branchId, $employeeId, $data);
            // The log row's id is the traceable half. The amount is not written here —
            // it is already durable on the row this id points at.
            Log::info("[CashboxService] Employee {$employeeId} recorded admin treasury log #{$log->id} at Branch ID: {$branchId}");

            return $log;
        } catch (\Exception $e) {
            Log::error("[CashboxService] FAILED to record an admin cashbox movement for Employee {$employeeId} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function handover(int $branchId, int $employeeId, array $data): array
    {
        try {
            $result = $this->innerService->handover($branchId, $employeeId, $data);
            Log::info("[CashboxService] Employee {$employeeId} completed a cash handover at Branch ID: {$branchId}");

            return $result;
        } catch (\Exception $e) {
            // The refusal path here is an underfunded main treasury — the one outcome
            // that must be explainable after the fact.
            Log::error("[CashboxService] FAILED handover for Employee {$employeeId} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    /** @return array{summary: array<string, mixed>, paginator: LengthAwarePaginator} */
    public function accountantCashbox(int $branchId, int $perPage = 10): array
    {
        return $this->innerService->accountantCashbox($branchId, $perPage);
    }
}
