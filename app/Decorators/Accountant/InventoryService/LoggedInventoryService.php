<?php

namespace App\Decorators\Accountant\InventoryService;

use App\Interfaces\Accountant\InventoryServiceInterface;
use App\Models\InventoryAdjustment;
use App\Models\InventoryOperation;
use App\Models\InventoryStock;
use App\Models\InventorySupplyRequest;
use App\Models\StudentDeliverable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The outermost layer of the inventory pipeline, Logged(Cached(Base)).
 *
 * Reads pass straight through — they are served from cache most of the time and logging
 * them would bury the writes. Every write logs its intent before the call and its outcome
 * after, so a stock figure that looks wrong can be traced to the employee, the branch and
 * the millisecond that moved it. Shape copied from LoggedTreasuryService.
 */
class LoggedInventoryService implements InventoryServiceInterface
{
    public function __construct(private InventoryServiceInterface $innerService) {}

    /** A log line must never be what breaks a stock write. */
    private function scalar(mixed $value, string $fallback = 'unknown'): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : $fallback;
    }

    /** Requests and claims name their item as an id OR a catalogue code (spec §2.6). */
    private function itemRef(array $data): string
    {
        return $this->scalar($data['itemId'] ?? $data['itemTitle'] ?? null);
    }

    public function mainStock(): array
    {
        return $this->innerService->mainStock();
    }

    public function branchStock(int $branchId): array
    {
        return $this->innerService->branchStock($branchId);
    }

    public function createRequest(array $data, int $branchId, int $employeeId): InventorySupplyRequest
    {
        $start = microtime(true);
        $item = $this->itemRef($data);
        $qty = $this->scalar($data['requestedQty'] ?? null);
        Log::info("[InventoryService] Employee {$employeeId} raising a supply request for {$qty} x {$item} at Branch ID: {$branchId}");

        try {
            $result = $this->innerService->createRequest($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InventoryService] Raised supply request #{$result->id} ({$result->code}) against Branch ID: {$result->source_branch_id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to raise a supply request for {$item} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function updateRequest(int $id, array $data, int $branchId): InventorySupplyRequest
    {
        $start = microtime(true);
        Log::info("[InventoryService] Branch ID: {$branchId} editing supply request #{$id}");

        try {
            $result = $this->innerService->updateRequest($id, $data, $branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InventoryService] Edited supply request #{$id} ({$result->code}) to {$result->requested_qty} units in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to edit supply request #{$id} for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function cancelRequest(int $id, int $branchId): InventorySupplyRequest
    {
        $start = microtime(true);
        Log::info("[InventoryService] Branch ID: {$branchId} cancelling supply request #{$id}");

        try {
            $result = $this->innerService->cancelRequest($id, $branchId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InventoryService] Cancelled supply request #{$id} ({$result->code}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to cancel supply request #{$id} for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function actionRequest(int $id, array $data, int $branchId, int $employeeId): InventorySupplyRequest
    {
        $start = microtime(true);
        $action = $this->scalar($data['action'] ?? null);
        Log::info("[InventoryService] Employee {$employeeId} at Branch ID: {$branchId} choosing to {$action} supply request #{$id}");

        try {
            $result = $this->innerService->actionRequest($id, $data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // The shipment id is the part worth having in the log: an approval that
            // created no shipment is the one failure this endpoint can hide. Read off the
            // relation the service already set rather than through the accessor — a
            // rejection never sets one, and a log line must not cost a query to say so.
            $shipment = $result->relationLoaded('shipment')
                ? $this->scalar($result->getRelation('shipment')?->id, 'none')
                : 'none';
            Log::info("[InventoryService] Supply request #{$id} is now {$this->scalar($result->status)} (shipment: {$shipment}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to {$action} supply request #{$id} for Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function adjust(array $data, int $branchId, int $employeeId): InventoryAdjustment
    {
        $start = microtime(true);
        $item = $this->itemRef($data);
        $type = $this->scalar($data['type'] ?? null);
        $change = $this->scalar($data['quantityChange'] ?? null);
        Log::info("[InventoryService] Employee {$employeeId} adjusting item {$item} by {$change} ({$type}) at Branch ID: {$branchId}");

        try {
            $result = $this->innerService->adjust($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InventoryService] Adjustment #{$result->id} took item {$result->inventory_item_id} from {$result->quantity_before} to {$result->quantity_after} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to adjust item {$item} by {$change} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function reconciliation(int $branchId): Collection
    {
        return $this->innerService->reconciliation($branchId);
    }

    public function applyReconciliation(array $data, int $branchId, int $employeeId): int
    {
        $start = microtime(true);
        $counted = is_array($data['items'] ?? null) ? count($data['items']) : 0;
        // The default is true and the contract body never sends the key (spec §2.7), so
        // the log has to say which path ran rather than echo a key that is usually absent.
        $mode = ($data['apply'] ?? true) ? 'and settling' : 'without settling';
        Log::info("[InventoryService] Employee {$employeeId} recording {$counted} shelf counts {$mode} at Branch ID: {$branchId}");

        try {
            $result = $this->innerService->applyReconciliation($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InventoryService] Reconciliation at Branch ID: {$branchId} adjusted {$result} of {$counted} counted items in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to reconcile {$counted} items at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function claimDeliverable(int $studentId, array $data, int $branchId, int $employeeId): StudentDeliverable
    {
        $start = microtime(true);
        $item = $this->itemRef($data);
        $qty = $this->scalar($data['quantity'] ?? 1);
        Log::info("[InventoryService] Employee {$employeeId} handing {$qty} x item {$item} to student {$studentId} at Branch ID: {$branchId}");

        try {
            $result = $this->innerService->claimDeliverable($studentId, $data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // due_back_at is cast to a Carbon, which scalar() would reject as unprintable
            // and report as a non-loan — the opposite of the truth. Format it here.
            $due = $result->due_back_at?->toDateTimeString() ?? 'not a loan';
            Log::info("[InventoryService] Deliverable #{$result->id} handed to student {$studentId} (due back: {$due}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // The arrears gate refuses here (spec §2.9), and a refusal is exactly what an
            // accountant will later insist never happened. It belongs in the log.
            Log::error("[InventoryService] FAILED to hand item {$item} to student {$studentId} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function addStockItem(array $data, int $branchId, int $employeeId): InventoryStock
    {
        $start = microtime(true);
        $title = $this->scalar($data['title'] ?? null);
        $qty = $this->scalar($data['quantity'] ?? 0);
        // Absent means the main warehouse (spec §4.1), which is a different shelf from
        // the caller's own — so the log has to say which one, not echo a missing key.
        $where = ($data['branchId'] ?? null) !== null
            ? 'Branch ID: '.$this->scalar($data['branchId'])
            : 'the main warehouse';
        Log::info("[InventoryService] Employee {$employeeId} stocking {$qty} x \"{$title}\" at {$where}");

        try {
            $result = $this->innerService->addStockItem($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[InventoryService] Item {$result->inventory_item_id} now holds {$result->quantity} units at Branch ID: {$result->branch_id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[InventoryService] FAILED to stock \"{$title}\" at {$where}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function dispense(array $data, int $branchId, int $employeeId): InventoryOperation
    {
        $start = microtime(true);
        $item = $this->itemRef($data);
        $qty = $this->scalar($data['quantity'] ?? 1);
        $to = $this->scalar($data['recipientName'] ?? null);
        Log::info("[InventoryService] Employee {$employeeId} dispensing {$qty} x item {$item} to {$to} at Branch ID: {$branchId}");

        try {
            $result = $this->innerService->dispense($data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // The voucher id is the half worth having: a sale that moved stock and booked
            // no money is the one failure this endpoint can hide.
            $voucher = $this->scalar($result->treasury_log_id, 'none');
            Log::info("[InventoryService] Operation {$result->code} recorded (treasury voucher: {$voucher}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // Both refusals land here — a shelf too empty to serve (409) and a cancelled
            // currency leg (422) — and both are exactly what somebody will later insist
            // never happened.
            Log::error("[InventoryService] FAILED to dispense {$qty} x item {$item} to {$to} at Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function operations(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->operations($branchId, $filters, $perPage);
    }
}
