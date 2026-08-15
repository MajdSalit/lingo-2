<?php

namespace App\Interfaces\Accountant;

interface FinancialReportServiceInterface
{
    /** Revenue, expenses, net and outstanding receivables for one branch over a window. */
    public function summary(int $branchId, string $start, string $end): array;

    /** Every active branch side by side. The one deliberately cross-branch read in this API. */
    public function branchComparison(string $start, string $end): array;

    /** Stubbed: nothing renders a file yet. */
    public function export(array $data): array;
}
