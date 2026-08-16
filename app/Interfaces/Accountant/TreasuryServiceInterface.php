<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use Illuminate\Pagination\LengthAwarePaginator;

interface TreasuryServiceInterface
{
    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator;

    public function dailyStats(int $branchId, string $date): array;

    /**
     * The single write path into the drawer. Every money-moving feature in the
     * Accountant API calls this rather than inserting a log itself.
     */
    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog;

    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog;

    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure;

    /**
     * The pre-closure count: what the system says is in the drawer against what the
     * cashier counted, and the difference between them. Read-only — it writes no
     * closure, no voucher and no discrepancy row (spec §4, endpoint 11).
     */
    public function verifyClosure(float $countedUsd, int $branchId): array;

    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator;
}
