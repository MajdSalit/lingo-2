<?php

namespace App\Http\Resources\Accountant;

use App\Models\ShipmentReceiptConfirmation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One receiving branch's assertion that a waybill arrived (spec §2.10).
 *
 * `shipment_id` and the `shipment` block are null whenever the typed tracking number
 * matched nothing, and that is reported rather than hidden: an unmatched confirmation is
 * a row somebody has to reconcile by hand, and a client showing it as though it were
 * matched is how that never happens.
 *
 * The shipment's own `status` is reported UNCHANGED, on purpose. Confirming receipt does
 * not flip it to `delivered` — that stays the target branch's explicit ladder move — so a
 * confirmation sitting against an `in_transit` shipment is the expected state, not a bug.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin ShipmentReceiptConfirmation
 */
class ShipmentReceiptConfirmationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $shipment = $this->whenLoaded('shipment');

        return [
            'id' => $this->id,
            'code' => $this->code,
            'tracking_no' => $this->tracking_no,
            'shipment_id' => $this->shipment_id,
            // The branch that confirmed — the receiving end, not the source.
            'branch_id' => $this->branch_id,
            'destination_branch' => $this->destination_branch,
            'carrier' => $this->carrier,
            'notes' => $this->notes,
            'confirmed_by' => $this->confirmed_by,
            'confirmed_at' => $this->created_at?->toDateTimeString(),
            // Enough of the matched shipment to see WHAT was confirmed without a second
            // request, and null when the number matched nothing at all.
            'shipment' => $this->shipment_id && $shipment
                ? [
                    'id' => $shipment->id,
                    'code' => $shipment->code,
                    // Deliberately the status as it stands: unchanged by this write.
                    'status' => $shipment->status instanceof \BackedEnum
                        ? $shipment->status->value
                        : $shipment->status,
                    'source_branch_id' => $shipment->source_branch_id,
                    'target_branch_id' => $shipment->target_branch_id,
                ]
                : null,
        ];
    }
}
