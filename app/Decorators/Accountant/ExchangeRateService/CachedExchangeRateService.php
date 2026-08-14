<?php

namespace App\Decorators\Accountant\ExchangeRateService;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedExchangeRateService implements ExchangeRateServiceInterface
{
    public function __construct(private ExchangeRateServiceInterface $innerService) {}

    public function current(): ?ExchangeRate
    {
        return Cache::remember('exchange_rate_current', 3600,
            fn () => $this->innerService->current());
    }

    public function currentRate(): float
    {
        return (float) ($this->current()?->syp_new_rate ?? 1.0);
    }

    public function update(array $data, int $employeeId): ExchangeRate
    {
        $result = $this->innerService->update($data, $employeeId);

        Cache::forget('exchange_rate_current');            // single object: one key to drop
        Cache::add('exchange_rates_version', 1, 3600);     // increment on a missing key lands
        Cache::increment('exchange_rates_version');        // on 1, which equals the read default

        return $result;
    }

    public function history(int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('exchange_rates_version', 1);
        $page = request()->integer('page', 1);

        return Cache::remember("exchange_rates_v{$version}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->history($perPage));
    }
}
