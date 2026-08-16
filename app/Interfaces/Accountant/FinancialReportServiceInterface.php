<?php

namespace App\Interfaces\Accountant;

interface FinancialReportServiceInterface
{
    /** Revenue, expenses, net and outstanding receivables for one branch over a window. */
    public function summary(int $branchId, string $start, string $end): array;

    /** Every active branch side by side. The one deliberately cross-branch read in this API. */
    public function branchComparison(string $start, string $end): array;

    /**
     * One branch's income broken down by treasury category over a window (spec §4,
     * endpoint 19) — where the money came from, largest first, with each source's share
     * of the total.
     *
     * Income only: an expense is not a revenue source, and mixing the two would report a
     * salary payment as a place money arrived from.
     */
    public function revenueSources(int $branchId, string $start, string $end): array;

    /**
     * One branch's income and expenses month by month for the last `$months` months,
     * oldest first and including the current, partial one (spec §4, endpoint 20).
     *
     * Takes the branch even though the plan's signature does not: these figures come out
     * of `main_treasury_logs`, spec §4.1 makes reports the caller's own branch, and spec
     * §5 requires the cache key to carry it. Without it every branch would share one
     * entry and the first caller's numbers would be served to all of them for an hour —
     * the leak Phase 1 shipped for real.
     */
    public function monthlyBreakdown(int $branchId, int $months): array;

    /** Stubbed: nothing renders a file yet. */
    public function export(array $data): array;
}
