<?php

namespace App\Http\Resources\Accountant;

use App\Enums\SupplyRequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One inventory_supply_requests row.
 *
 * `item_id` is the catalogue id it resolved to and `item_title` the text that was typed
 * — spec §3.4 keeps both on purpose, so a request raised against a title that was later
 * renamed still reads as it was written.
 *
 * `shipment_id` is the contract's `shipmentId`: null everywhere except on the response to
 * an approval, which is the only call that creates one. The service sets the relation, so
 * this costs no query there.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class SupplyRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'item_id' => $this->inventory_item_id,
            'item_code' => $this->item?->code,
            'item_title' => $this->item_title,
            'source_branch_id' => $this->source_branch_id,
            'source_branch_name' => $this->sourceBranch?->name,
            'target_branch_id' => $this->target_branch_id,
            'target_branch_name' => $this->targetBranch?->name,
            'requested_qty' => (int) $this->requested_qty,
            'approved_qty' => $this->approved_qty !== null ? (int) $this->approved_qty : null,
            'status' => $this->status instanceof SupplyRequestStatus
                ? $this->status->value
                : $this->status,
            'reason' => $this->reason,
            'rejection_reason' => $this->rejection_reason,
            'requested_by' => $this->requested_by,
            'actioned_by' => $this->actioned_by,
            'actioned_at' => $this->actioned_at?->toDateTimeString(),
            'shipment_id' => $this->shipment?->id,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
