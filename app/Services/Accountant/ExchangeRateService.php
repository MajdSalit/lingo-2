<?php

namespace App\Services\Accountant;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

class ExchangeRateService implements ExchangeRateServiceInterface
{
    #[Override]
    public function current(): ?ExchangeRate
    {
        return ExchangeRate::latest('id')->first();
    }

    #[Override]
    public function currentRate(): float
    {
        // Falls back to 1.0, never 0: this value is a divisor in every USD conversion
        // and treasury writes must not fail because nobody has set a rate yet.
        return (float) ($this->current()?->syp_new_rate ?? 1.0);
    }

    #[Override]
    public function update(array $data, int $employeeId): ExchangeRate
    {
        // Insert, never update. The rows are the audit trail.
        return ExchangeRate::create([
            'syp_new_rate' => $data['syp_new_rate'],
            'notes' => $data['notes'] ?? null,
            'updated_by' => $employeeId,
        ]);
    }

    #[Override]
    public function history(int $perPage = 15): LengthAwarePaginator
    {
        return ExchangeRate::with('updatedBy.user')->latest('id')->paginate($perPage);
    }
}
