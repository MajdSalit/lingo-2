<?php

namespace App\Decorators\Accountant\DashboardService;

use App\Interfaces\Accountant\DashboardServiceInterface;
use App\Models\DashboardActivityDismissal;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * The logging layer of the dashboard pipeline, Logged(Cached(Base)).
 *
 * Both reads are unlogged, like every other read in this folder. The dismissal is logged
 * at both outcomes, and for a reason no other write here has: it is the one operation in
 * this API whose URL says DELETE and whose contract says "hide". If somebody ever comes
 * asking whether the dashboard removed an audit line, this log line — naming the audit id
 * and the dismissal row, and never a deletion — is the answer.
 */
class LoggedDashboardService implements DashboardServiceInterface
{
    public function __construct(private DashboardServiceInterface $innerService) {}

    public function overview(int $branchId, string $timeframe = 'month'): array
    {
        return $this->innerService->overview($branchId, $timeframe);
    }

    public function activities(array $filters, int $branchId, int $employeeId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->activities($filters, $branchId, $employeeId, $perPage);
    }

    public function dismissActivity(int $auditLogId, int $employeeId, int $branchId): DashboardActivityDismissal
    {
        $start = microtime(true);
        Log::info("[DashboardService] Employee {$employeeId} dismissing audit line {$auditLogId} from their own feed on Branch ID: {$branchId} (the audit line itself is NOT deleted)");

        try {
            $result = $this->innerService->dismissActivity($auditLogId, $employeeId, $branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[DashboardService] Dismissal #{$result->id} recorded for audit line {$auditLogId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // A missing audit line (404) and another branch's (403) both land here.
            Log::warning("[DashboardService] REFUSED dismissal of audit line {$auditLogId} by employee {$employeeId} "
                ."on Branch ID: {$branchId}. Reason: ".$e->getMessage());
            throw $e;
        }
    }
}
