<?php

namespace App\Interfaces\Admin;

interface PayrollApprovalServiceInterface
{
    /**
     * Bulk-flips pending_approval → approved for both payroll tables for one month.
     * `approvePayroll(string, int)` was declared here but never implemented, which made
     * the concrete class unresolvable; the routes were commented out so it never fired.
     */
    public function approveMonth(string $monthString): array;
}
