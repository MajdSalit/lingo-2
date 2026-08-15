<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Raising a supply request. Body keys are camelCase, matching the contract and the
 * `$data` shapes frozen on InventoryServiceInterface — unlike Phase 1, which converted
 * its bodies to snake_case. Responses stay snake_case either way.
 */
class StoreSupplyRequestRequest extends FormRequest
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
            'itemId' => ['required_without:itemTitle', 'alpha_dash'],
            // The contract sends this, not an id. The service resolves it to a catalogue
            // row and stores the typed text for the audit trail (spec §3.4).
            'itemTitle' => ['required_without:itemId', 'string', 'max:255'],
            // Must equal the caller's own branch; that is a 403 from the service, not a
            // validation error, because it is an authorisation rule (spec §2.2).
            'targetBranchId' => ['required', 'integer', 'exists:branches,id'],
            // Optional: a branch asks the main warehouse unless it says otherwise.
            'sourceBranchId' => ['nullable', 'integer', 'exists:branches,id'],
            'requestedQty' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
