<?php

namespace App\Decorators\Accountant\FinancialReportService;

use App\Interfaces\Accountant\FinancialReportServiceInterface;
use Illuminate\Support\Facades\Log;

class LoggedFinancialReportService implements FinancialReportServiceInterface
{
    public function __construct(private FinancialReportServiceInterface $innerService) {}

    public function summary(int $branchId, string $start, string $end): array
    {
        return $this->innerService->summary($branchId, $start, $end);
    }

    /**
     * Logged because it is the one cross-branch read in the Accountant API: if branch
     * scoping is ever questioned, this line is the record of who looked at everyone.
     */
    public function branchComparison(string $start, string $end): array
    {
        $start_time = microtime(true);
        Log::info("[FinancialReportService] Cross-branch comparison requested for {$start}..{$end}");

        try {
            $result = $this->innerService->branchComparison($start, $end);
            $ms = round((microtime(true) - $start_time) * 1000, 2);
            Log::info('[FinancialReportService] Compared '.count($result)." branches in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[FinancialReportService] FAILED to compare branches. Error: '.$e->getMessage());
            throw $e;
        }
    }

    public function revenueSources(int $branchId, string $start, string $end): array
    {
        return $this->innerService->revenueSources($branchId, $start, $end);
    }

    public function monthlyBreakdown(int $branchId, int $months): array
    {
        return $this->innerService->monthlyBreakdown($branchId, $months);
    }

    public function export(array $data): array
    {
        Log::info("[FinancialReportService] Export requested: {$data['report_type']} as {$data['file_format']}");

        return $this->innerService->export($data);
    }
}
