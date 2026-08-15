<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Raising a shipment. Body keys are camelCase, matching the contract and the `$data`
 * shape frozen on ShipmentServiceInterface; responses stay snake_case.
 *
 * Three things the contract sends are deliberately NOT accepted: `transferType` is
 * derived from the branches' is_main_warehouse flags, `itemsValueUSD` is recomputed from
 * the lines, and `totalAmountUSD` is computed on read. All three would otherwise be a
 * client-supplied number free to disagree with the rows behind it (spec §3.5).
 */
class StoreShipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'targetBranchId' => ['required', 'integer', 'exists:branches,id'],
            // Optional, and must be the caller's own branch when sent — that is a 403
            // from the service, not a validation error, because it is an authorisation
            // rule (spec §2.2). Omitting it means "out of my branch", which is the only
            // value it may ever hold.
            'sourceBranchId' => ['nullable', 'integer', 'exists:branches,id'],
            // A shipment may legitimately be raised empty and have its lines added by an
            // approval later; the ladder simply moves nothing for it.
            'items' => ['nullable', 'array'],
            // Either an integer id or a catalogue code like 'MN-BK-101' (spec §2.6), so
            // the type cannot be pinned here; alpha_dash keeps arrays and punctuation out
            // of the resolver and matches every code the catalogue issues.
            'items.*.itemId' => ['required', 'alpha_dash'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            // The carrier's fee, in USD. Booked as one treasury expense at the source
            // branch on dispatch (spec §2.5), not here — a pending shipment has engaged
            // nobody yet.
            'shippingFeeUSD' => ['nullable', 'numeric', 'min:0'],
            'carrier' => ['nullable', 'string', 'max:255'],
            'trackingNo' => ['nullable', 'string', 'max:255'],
            'itemsSummary' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
