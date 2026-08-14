<?php

namespace App\Interfaces\Admin;

interface PayrollApprovalServiceInterface
{
    /**
     * Approve a pending payroll for a specific domain.
     *
     * @param  string  $domain  ('teacher' or 'employee')
     * @return bool True if successfully approved, False if not found or invalid state.
     */
    public function approvePayroll(string $domain, int $id): bool;
}
