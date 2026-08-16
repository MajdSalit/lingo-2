<?php

namespace App\Http\Requests\Accountant;

use App\Enums\InventoryTxType;
use App\Enums\RecipientCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Handing stock over the counter — `POST /inventory/branch/{branchId}/dispense`.
 *
 * Two rules here are worth reading twice:
 *
 * - The branch comes from the URL, written over anything the body said, for the same
 *   reason as StoreInventoryItemRequest: the service compares what it is handed, so the
 *   body must not be able to choose which shelf it empties.
 * - The cancelled currency's legs are DECLARED here so they survive validated() and reach
 *   the service, which refuses a non-zero value with a 422 (spec §2.2). Leaving them
 *   undeclared would strip them silently, and a cashier's "I took 50,000 old pounds"
 *   would vanish between the form and the drawer — which is the failure the rule exists
 *   to prevent, wearing a passing test's clothes.
 *
 * Body keys are camelCase, matching the contract and the `$data` shape frozen on
 * InventoryServiceInterface; responses stay snake_case.
 */
class DispenseInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['branchId' => (int) $this->route('branchId')]);
    }

    public function rules(): array
    {
        return [
            // Must equal the caller's own branch; that is a 403 from the service, not a
            // validation error, because it is an authorisation rule (spec §4.1).
            'branchId' => ['required', 'integer', 'exists:branches,id'],
            // Either an integer id or a catalogue code like 'MN-BK-101' (spec §2.6), so
            // the type cannot be pinned here.
            'itemId' => ['required', 'alpha_dash'],
            'quantity' => ['required', 'integer', 'min:1'],
            // Decides the DIRECTION of the stock movement, so it is pinned here and
            // re-checked in the service, which is also called directly.
            'txType' => ['required', Rule::in(InventoryTxType::values())],
            'recipientCategory' => ['required', Rule::in(RecipientCategory::values())],
            // Free text on purpose: a teacher or an administrator has no row to read a
            // name from, which is the whole reason this is not a deliverable (spec §2.4).
            'recipientName' => ['required', 'string', 'max:255'],
            // Resolved to a students row when it matches one, stored as typed either way.
            'academicId' => ['nullable', 'string', 'max:64'],
            // Only a sale may carry these; the service refuses money on an issue or a
            // return. min:0 here and again inside TreasuryService::record(), which is the
            // one place a voucher's legs are really guarded.
            'amountUSD' => ['nullable', 'numeric', 'min:0'],
            'amountSypNew' => ['nullable', 'numeric', 'min:0'],
            // Accepted, then refused by the service unless zero. Both spellings the v4
            // bodies use, because a leg refused under one name and ignored under the
            // other is the same silent loss.
            'sypOld' => ['nullable', 'numeric'],
            'sypOldAmount' => ['nullable', 'numeric'],
        ];
    }
}
