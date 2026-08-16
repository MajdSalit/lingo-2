<?php

namespace App\Decorators\Accountant\FinancialReportService;

use App\Interfaces\Accountant\FinancialReportServiceInterface;
use Illuminate\Support\Facades\Cache;

/**
 * TTL-only, no invalidation, deliberately.
 *
 * Neither report has a write path of its own: they read treasury logs, enrolments and
 * closures that a dozen other services write. A version counter would have to be bumped
 * from every one of them, so an hour of staleness is accepted instead — these are
 * management summaries, not the cash drawer.
 */
class CachedFinancialReportService implements FinancialReportServiceInterface
{
    public function __construct(private FinancialReportServiceInterface $innerService) {}

    public function summary(int $branchId, string $start, string $end): array
    {
        // The branch belongs in the key. Without it every branch shares one entry and
        // whichever accountant asks first serves their figures to all the others.
        return Cache::remember("financial_summary_{$branchId}_{$start}_{$end}", 3600,
            fn () => $this->innerService->summary($branchId, $start, $end));
    }

    public function branchComparison(string $start, string $end): array
    {
        // No branch in the key on purpose: the answer is the same for every caller.
        return Cache::remember("branch_comparison_{$start}_{$end}", 3600,
            fn () => $this->innerService->branchComparison($start, $end));
    }

    public function revenueSources(int $branchId, string $start, string $end): array
    {
        // The branch belongs in the key, for the same reason it does on summary() above
        // and because spec §5 requires it: this reads main_treasury_logs, which is one
        // branch's drawer.
        return Cache::remember("revenue_sources_{$branchId}_{$start}_{$end}", 3600,
            fn () => $this->innerService->revenueSources($branchId, $start, $end));
    }

    public function monthlyBreakdown(int $branchId, int $months): array
    {
        // No date in the key, unlike the two above, because the window is derived from
        // NOW rather than from the request. The TTL is what expires it, and an hour-old
        // chart of the last twelve months is off by at most an hour of the current one.
        return Cache::remember("monthly_breakdown_{$branchId}_{$months}", 3600,
            fn () => $this->innerService->monthlyBreakdown($branchId, $months));
    }

    /** Not cached: every call mints a fresh file name and expiry. */
    public function export(array $data): array
    {
        return $this->innerService->export($data);
    }
}
