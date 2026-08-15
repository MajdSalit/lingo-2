<?php

namespace App\Http\Resources\Accountant;

use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Models\ShipmentItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One shipments row and its lines.
 *
 * `total_amount_usd` comes from the model accessor, which sums the fee and the line
 * value on read — the column does not exist and must not (spec §3.5). `items_value_usd`
 * is the stored recomputation of the lines, so the two figures the accountant compares
 * are the two the row actually holds.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract —
 * the same treatment every other Accountant resource got. The contract's `totalAmountUSD`
 * is therefore `total_amount_usd` here.
 */
class ShipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'supply_request_id' => $this->inventory_supply_request_id,
            'source_branch_id' => $this->source_branch_id,
            'source_branch_name' => $this->sourceBranch?->name,
            'target_branch_id' => $this->target_branch_id,
            'target_branch_name' => $this->targetBranch?->name,
            'transfer_type' => $this->transfer_type instanceof ShipmentTransferType
                ? $this->transfer_type->value
                : $this->transfer_type,
            'status' => $this->status instanceof ShipmentStatus
                ? $this->status->value
                : $this->status,
            'shipping_fee_usd' => (float) $this->shipping_fee_usd,
            'items_value_usd' => (float) $this->items_value_usd,
            'total_amount_usd' => (float) $this->total_amount_usd,
            'items_summary' => $this->items_summary,
            'carrier' => $this->carrier,
            'tracking_no' => $this->tracking_no,
            // The shipping-fee expense booked at dispatch, so the accountant can open the
            // voucher from the shipment. Null until dispatch, and for a fee-free move.
            'treasury_log_id' => $this->treasury_log_id,
            'created_by' => $this->created_by,
            'dispatched_at' => $this->dispatched_at?->toDateTimeString(),
            'delivered_at' => $this->delivered_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
            // whenLoaded, not a bare relation read: the list endpoint eager-loads these,
            // and a resource that lazy-loads them turns one page into 15 extra queries.
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (ShipmentItem $line) => [
                // The CATALOGUE item id, matching InventoryItemStockResource: nothing in
                // the API accepts a shipment_items row id, so returning it as `id` would
                // hand the frontend a number it can never use.
                'id' => $line->inventory_item_id,
                'line_id' => $line->id,
                'code' => $line->item?->code,
                'title' => $line->item?->title,
                'quantity' => (int) $line->quantity,
                'unit_cost_usd' => (float) $line->unit_cost_usd,
                'line_total_usd' => (float) $line->unit_cost_usd * (int) $line->quantity,
            ])->values()),
        ];
    }
}
