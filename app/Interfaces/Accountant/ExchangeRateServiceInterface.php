<?php

namespace App\Interfaces\Accountant;

use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;

interface ExchangeRateServiceInterface
{
    public function current(): ?ExchangeRate;

    /** Every USD↔SYP-new conversion in the Accountant API goes through this. */
    public function currentRate(): float;

    public function update(array $data, int $employeeId): ExchangeRate;

    public function history(int $perPage = 15): LengthAwarePaginator;
}
