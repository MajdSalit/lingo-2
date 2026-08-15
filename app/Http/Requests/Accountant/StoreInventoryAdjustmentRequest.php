<?php

namespace App\Http\Requests\Accountant;

use App\Enums\InventoryAdjustmentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A hand-written stock movement: damage, loss or correction.
 *
 * `type` is pinned to those three values here as well as in the service. The other five
 * cases of InventoryAdjustmentType are written by the machinery that owns them, and a
 * caller able to send `shipment_out` could forge a movement that reads as a dispatch no
 * shipment ever made — the ledger would balance and its story would be a lie.
 *
 * Body keys are camelCase, matching the contract and the `$data` shape frozen on
 * InventoryServiceInterface; responses stay snake_case.
 */
class StoreInventoryAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Either an integer id or a catalogue code like 'MN-BK-101' (spec §2.6), so
            // the type cannot be pinned here; alpha_dash keeps arrays and punctuation out
            // of the resolver and matches every code the catalogue issues.
            'itemId' => ['required', 'alpha_dash'],
            // Must equal the caller's own branch; that is a 403 from the service, not a
            // validation error, because it is an authorisation rule (spec §2.2).
            'branchId' => ['required', 'integer', 'exists:branches,id'],
            'type' => ['required', Rule::in([
                InventoryAdjustmentType::DAMAGE->value,
                InventoryAdjustmentType::LOSS->value,
                InventoryAdjustmentType::CORRECTION->value,
            ])],
            // Signed: negative writes stock off, positive puts it back. Zero is refused
            // rather than accepted as a no-op — InventoryMovementService allows a zero
            // delta because reconciliation genuinely produces one, but a client asking to
            // adjust a shelf by nothing has made a mistake, and answering 201 to it would
            // leave a ledger row explaining a movement that never happened.
            'quantityChange' => ['required', 'integer', 'not_in:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
