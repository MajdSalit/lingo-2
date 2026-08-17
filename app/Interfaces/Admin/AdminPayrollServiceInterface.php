<?php

namespace App\Interfaces\Admin;

use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Admin "Finanace" payroll surface (spec §5.1).
 *
 * Pay is per session; hours and `hourRate` are DERIVED at read time and merely
 * reported (spec §3). Nothing here stores an hourly rate — spec §2.3 rejects one
 * by name because it would put `gross_salary` under two authors.
 */
interface AdminPayrollServiceInterface
{
    /** @return array{items: array, totals: array, paginator: LengthAwarePaginator} */
    public function index(int $branchId, string $month, string $role, int $perPage = 10): array;

    public function details(int $branchId, int $teacherId, string $month): array;

    public function approve(int $branchId, int $reportId, int $employeeId): array;

    public function confirmFunds(int $branchId, int $reportId, int $employeeId): array;
}
