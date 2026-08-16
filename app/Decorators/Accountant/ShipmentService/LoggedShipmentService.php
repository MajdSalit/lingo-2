<?php

namespace App\Decorators\Accountant\ShipmentService;

use App\Interfaces\Accountant\ShipmentServiceInterface;
use App\Models\Shipment;
use App\Models\ShipmentReceiptConfirmation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * The outermost layer of the shipment pipeline, Logged(Cached(Base)).
 *
 * The board passes straight through; the two writes are logged either side of the call.
 * A status change here is the single most consequential write in the subsystem — it takes
 * units off one shelf, puts them on another and books a carrier's fee — so both its
 * intent and its outcome are recorded. Shape copied from LoggedTreasuryService.
 */
class LoggedShipmentService implements ShipmentServiceInterface
{
    public function __construct(private ShipmentServiceInterface $innerService) {}

    /** A log line must never be what breaks a stock write. */
    private function scalar(mixed $value, string $fallback = 'unknown'): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : $fallback;
    }

    public function list(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->list($filters, $perPage);
    }

    public function create(array $data, int $branchId, int $employeeId): Shipment
    {
        $start = microtime(true);
        $target = $this->scalar($data['targetBranchId'] ?? null);
        $lines = is_array($data['items'] ?? null) ? count($data['items']) : 0;
        Log::info("[ShipmentService] Employee {$employeeId} raising a shipment from Branch ID: {$branchId} to Branch ID: {$target} with {$lines} line(s)");

        try {
            $result = $this->innerService->create($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[ShipmentService] Raised shipment #{$result->id} ({$result->code}, {$this->scalar($result->transfer_type)}) valued at {$result->items_value_usd} USD in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[ShipmentService] FAILED to raise a shipment from Branch ID: {$branchId} to Branch ID: {$target}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updateStatus(int $id, string $newStatus, int $branchId, int $employeeId): Shipment
    {
        $start = microtime(true);
        Log::info("[ShipmentService] Employee {$employeeId} at Branch ID: {$branchId} moving shipment #{$id} to {$newStatus}");

        try {
            $result = $this->innerService->updateStatus($id, $newStatus, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // The treasury log id is worth a line of its own: a dispatch that booked no
            // shipping expense when a fee was set is invisible in the shipment row alone.
            $expense = $this->scalar($result->treasury_log_id, 'none');
            Log::info("[ShipmentService] Shipment #{$id} ({$result->code}) is now {$this->scalar($result->status)} (shipping expense: {$expense}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // The ladder's 400s and the branch rules' 403s land here, and both are
            // refusals a caller will later insist never happened.
            Log::error("[ShipmentService] FAILED to move shipment #{$id} to {$newStatus} for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function confirmReceipt(array $data, int $branchId, int $employeeId): ShipmentReceiptConfirmation
    {
        $start = microtime(true);
        $trackingNo = $this->scalar($data['trackingNo'] ?? null);
        Log::info("[ShipmentService] Branch ID: {$branchId} confirming receipt of waybill {$trackingNo}");

        try {
            $result = $this->innerService->confirmReceipt($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // Whether the number resolved is the whole point of the line: an unmatched
            // confirmation is a row somebody has to reconcile by hand later, and it is
            // indistinguishable from a matched one in the response.
            $matched = $this->scalar($result->shipment_id, 'UNMATCHED');
            Log::info("[ShipmentService] Receipt {$result->code} recorded for waybill {$trackingNo} (shipment: {$matched}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[ShipmentService] FAILED to confirm receipt of waybill {$trackingNo} for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
