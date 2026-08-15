<?php

namespace App\Http\Resources\Accountant;

use App\Enums\InventoryAdjustmentType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the append-only movement ledger, as the answer to POST /inventory/adjustments.
 *
 * `new_stock_level` is the contract's `newStockLevel`, and it is `quantity_after` off the
 * ledger row rather than a re-read of `inventory_stocks` — the two are written in the same
 * transaction, and re-reading the stock row would report a quantity a later movement had
 * already changed, which is not the result of the call being answered.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class InventoryAdjustmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item_id' => $this->inventory_item_id,
            'item_code' => $this->item?->code,
            'item_title' => $this->item?->title,
            'branch_id' => $this->branch_id,
            'type' => $this->type instanceof InventoryAdjustmentType
                ? $this->type->value
                : $this->type,
            'quantity_change' => (int) $this->quantity_change,
            'quantity_before' => (int) $this->quantity_before,
            'new_stock_level' => (int) $this->quantity_after,
            'reason' => $this->reason,
            'shipment_id' => $this->shipment_id,
            'student_id' => $this->student_id,
            'performed_by' => $this->performed_by,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
