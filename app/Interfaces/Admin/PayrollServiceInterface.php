<?php

namespace App\Interfaces\Admin;

interface PayrollServiceInterface
{
    /**
     * Get the aggregated and paginated payroll summary.
     *
     * @param  string  $monthString  e.g., "Nov-2025"
     * @param  string  $role  e.g., "Teacher"
     */
    public function getPayrollSummary(string $monthString, string $role, int $page): array;
}
