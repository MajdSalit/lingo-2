<?php

namespace App\Decorators\Admin\FinanceService;

use App\Interfaces\Admin\FinanceServiceInterface;
use Illuminate\Support\Facades\Log;

class LoggedFinanceService implements FinanceServiceInterface
{
    public function __construct(private FinanceServiceInterface $innerService) {}

    public function getAllInvoices(int $perPage = 8): array
    {
        $start = microtime(true);
        Log::info('[FinanceService] Fetching invoices');

        try {
            $result = $this->innerService->getAllInvoices($perPage);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[FinanceService] Fetched invoices in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[FinanceService] FAILED to fetch invoices: '.$e->getMessage());
            throw $e;
        }
    }

    public function getSalaries(array $filters): array
    {
        $start = microtime(true);
        Log::info('[FinanceService] Fetching salaries');

        try {
            $result = $this->innerService->getSalaries($filters);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[FinanceService] Fetched salaries in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[FinanceService] FAILED to fetch salaries: '.$e->getMessage());
            throw $e;
        }
    }

    public function editSalary(int $employeeId, array $data): array
    {
        $start = microtime(true);
        Log::info("[FinanceService] Updating salary for Employee ID: {$employeeId}");

        try {
            $result = $this->innerService->editSalary($employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[FinanceService] Updated salary for Employee ID: {$employeeId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[FinanceService] FAILED to update salary for Employee ID: {$employeeId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
