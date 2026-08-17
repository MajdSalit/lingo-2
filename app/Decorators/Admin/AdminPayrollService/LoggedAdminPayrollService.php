<?php

namespace App\Decorators\Admin\AdminPayrollService;

use App\Interfaces\Admin\AdminPayrollServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * The only layer over the Admin payroll service — Logged(Base), no cache (spec §4.5).
 *
 * Payroll is not cached on purpose: the two reads are a filtered month view whose figures
 * change the moment the approval ladder moves, and serving an hour-old `netSalary` beside
 * an "approved" badge is how a teacher gets told the wrong number.
 *
 * The two writes are money decisions and both log. Request bodies never enter the log —
 * they carry salary figures.
 */
class LoggedAdminPayrollService implements AdminPayrollServiceInterface
{
    public function __construct(private AdminPayrollServiceInterface $innerService) {}

    /** @return array{items: array, totals: array, paginator: LengthAwarePaginator} */
    public function index(int $branchId, string $month, string $role, int $perPage = 10): array
    {
        return $this->innerService->index($branchId, $month, $role, $perPage);
    }

    public function details(int $branchId, int $teacherId, string $month): array
    {
        return $this->innerService->details($branchId, $teacherId, $month);
    }

    public function approve(int $branchId, int $reportId, int $employeeId): array
    {
        try {
            $result = $this->innerService->approve($branchId, $reportId, $employeeId);
            Log::info("[AdminPayrollService] Employee {$employeeId} approved payroll report #{$reportId} at Branch ID: {$branchId}");

            return $result;
        } catch (\Exception $e) {
            // A refused approval is exactly what somebody will later insist never
            // happened, so the refusal is logged as loudly as the success.
            Log::error("[AdminPayrollService] FAILED to approve payroll report #{$reportId} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function confirmFunds(int $branchId, int $reportId, int $employeeId): array
    {
        try {
            $result = $this->innerService->confirmFunds($branchId, $reportId, $employeeId);
            Log::info("[AdminPayrollService] Employee {$employeeId} confirmed funds for payroll report #{$reportId} at Branch ID: {$branchId}");

            return $result;
        } catch (\Exception $e) {
            Log::error("[AdminPayrollService] FAILED to confirm funds for payroll report #{$reportId} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
