<?php

namespace App\Decorators\Accountant\ExchangeRateService;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedExchangeRateService implements ExchangeRateServiceInterface
{
    public function __construct(private ExchangeRateServiceInterface $innerService) {}

    public function current(): ?ExchangeRate
    {
        return $this->innerService->current();
    }

    public function currentRate(): float
    {
        return $this->innerService->currentRate();
    }

    public function update(array $data, int $employeeId): ExchangeRate
    {
        $start = microtime(true);
        Log::info("[ExchangeRateService] Employee {$employeeId} setting rate to {$data['syp_new_rate']}");

        try {
            $result = $this->innerService->update($data, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[ExchangeRateService] Rate set to {$data['syp_new_rate']} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[ExchangeRateService] FAILED to set rate. Error: '.$e->getMessage());
            throw $e;
        }
    }

    public function history(int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->history($perPage);
    }
}
