<?php

namespace App\Decorators\Admin\FinanceService;

use App\Interfaces\Admin\FinanceServiceInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Caching hardcoded data buys nothing today. This layer exists so the pipeline shape
 * stays uniform with every other service — once the invoice and salary tables land,
 * the reads below become real queries and the cache starts earning its keep.
 */
class CachedFinanceService implements FinanceServiceInterface
{
    public function __construct(private FinanceServiceInterface $innerService) {}

    public function getAllInvoices(int $perPage = 8): array
    {
        $version = Cache::get('finance_version', 1);
        $page = request()->integer('page', 1);

        return Cache::remember("invoices_v{$version}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->getAllInvoices($perPage));
    }

    public function getSalaries(array $filters): array
    {
        $version = Cache::get('finance_version', 1);
        // Filters are part of the key: a different filter set is a different result set
        $key = 'salaries_v'.$version.'_'.md5(json_encode($filters));

        return Cache::remember($key, 3600, fn () => $this->innerService->getSalaries($filters));
    }

    public function editSalary(int $employeeId, array $data): array
    {
        $result = $this->innerService->editSalary($employeeId, $data);
        Cache::increment('finance_version');   // orphans every cached page at once

        return $result;
    }
}
