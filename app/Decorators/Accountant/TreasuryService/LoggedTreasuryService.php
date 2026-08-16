<?php

namespace App\Decorators\Accountant\TreasuryService;

use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedTreasuryService implements TreasuryServiceInterface
{
    public function __construct(private TreasuryServiceInterface $innerService) {}

    /** A log line must never be what breaks a money write. */
    private function scalar(mixed $value, string $fallback = 'unknown'): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : $fallback;
    }

    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->transactions($branchId, $filters, $perPage);
    }

    public function dailyStats(int $branchId, string $date): array
    {
        return $this->innerService->dailyStats($branchId, $date);
    }

    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $start = microtime(true);
        $type = $this->scalar($data['transaction_type'] ?? null);
        Log::info("[TreasuryService] Employee {$employeeId} recording a {$type} voucher for Branch ID: {$branchId}");

        try {
            $result = $this->innerService->record($branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[TreasuryService] Recorded voucher #{$result->id} ({$type}, {$result->amount} SYP-new) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[TreasuryService] FAILED to record a {$type} voucher for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog
    {
        $start = microtime(true);
        Log::info("[TreasuryService] Employee {$employeeId} reversing voucher #{$logId}");

        try {
            $result = $this->innerService->reverse($logId, $employeeId, $reason);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[TreasuryService] Reversed voucher #{$logId} with voucher #{$result->id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[TreasuryService] FAILED to reverse voucher #{$logId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure
    {
        $start = microtime(true);
        $treasuryId = $this->scalar($data['treasury_id'] ?? null);
        $date = $this->scalar($data['closure_date'] ?? null);
        Log::info("[TreasuryService] Employee {$employeeId} closing treasury {$treasuryId} for {$date}");

        try {
            $result = $this->innerService->close($branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[TreasuryService] Closed treasury {$treasuryId} for {$date} with a discrepancy of {$result->discrepancy} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[TreasuryService] FAILED to close treasury {$treasuryId} for {$date}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Logged rather than passed through silently: a mismatched drawer is exactly the
     * event somebody reads the log to reconstruct afterwards, and this is the only trace
     * of it — verifyClosure() writes nothing, so there is no row to find later.
     */
    public function verifyClosure(float $countedUsd, int $branchId): array
    {
        $result = $this->innerService->verifyClosure($countedUsd, $branchId);

        Log::info("[TreasuryService] Closure count for Branch ID: {$branchId} came back "
            .$this->scalar($result['result'] ?? null)
            .' (difference '.$this->scalar($result['difference_usd'] ?? null).' USD)');

        return $result;
    }

    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->serials($branchId, $filters, $perPage);
    }
}
