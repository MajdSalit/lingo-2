<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One open physical count, presented as the discrepancy it represents.
 *
 * `system_stock` is the SNAPSHOT taken when the count was recorded, not today's quantity
 * (spec §3.8): a discrepancy found on Monday must still read as what the counter saw, even
 * after Tuesday's shipment moved the shelf. The adjustment that later settles it does the
 * opposite and recomputes against live stock inside the lock — the two numbers answer two
 * different questions, and confusing them is how a settled count writes the wrong delta.
 *
 * `discrepancy_qty` is counted − system: negative means the shelf is short.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class InventoryDiscrepancyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The catalogue id, as everywhere else in this folder: no endpoint accepts a
            // count row id or a stock row id.
            'item_id' => $this->inventory_item_id,
            'item_code' => $this->item?->code,
            'item_name' => $this->item?->title,
            'branch_id' => $this->branch_id,
            'system_stock' => (int) $this->system_qty,
            'physical_stock' => (int) $this->counted_qty,
            'discrepancy_qty' => (int) $this->counted_qty - (int) $this->system_qty,
            'counted_by' => $this->counted_by,
            'counted_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
