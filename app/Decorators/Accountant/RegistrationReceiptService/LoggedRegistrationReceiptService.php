<?php

namespace App\Decorators\Accountant\RegistrationReceiptService;

use App\Interfaces\Accountant\RegistrationReceiptServiceInterface;
use App\Models\RegistrationReceipt;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * The logging layer of the registration-receipt pipeline, Logged(Cached(Base)).
 *
 * The read is unlogged, like every other read in this folder; the collection is logged at
 * both outcomes, because a receipt refused at the counter is the one event here somebody
 * will come back and dispute.
 */
class LoggedRegistrationReceiptService implements RegistrationReceiptServiceInterface
{
    public function __construct(private RegistrationReceiptServiceInterface $innerService) {}

    /** A log line must never be what breaks a money write. */
    private function scalar(mixed $value, string $fallback = '0'): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : $fallback;
    }

    public function index(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->index($filters, $branchId, $perPage);
    }

    public function collect(int $receiptId, array $data, int $branchId, int $employeeId): RegistrationReceipt
    {
        $start = microtime(true);
        $received = $this->scalar($data['amountUSD'] ?? 0);
        Log::info("[RegistrationReceiptService] Employee {$employeeId} collecting receipt {$receiptId} on Branch ID: {$branchId} ({$received} USD)");

        try {
            $result = $this->innerService->collect($receiptId, $data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[RegistrationReceiptService] Receipt {$result->code} collected as voucher #{$result->treasury_log_id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // Every refusal lands here — a foreign branch (403), a receipt already off
            // the queue (409), a cancelled-currency leg (422) and, above all, the
            // strict-match 400, which is the one a clerk will insist they typed right.
            Log::warning("[RegistrationReceiptService] REFUSED collection of receipt {$receiptId} on Branch ID: "
                ."{$branchId} ({$received} USD). Reason: ".$e->getMessage());
            throw $e;
        }
    }
}
