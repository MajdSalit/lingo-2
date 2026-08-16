<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Putting a catalogue item on a shelf — `POST /inventory/branch/{branchId}/items` and
 * `POST /inventory/main/items`, which are one service method behind two URLs.
 *
 * The location comes from the URL and only from the URL. prepareForValidation() writes
 * `branchId` from the route segment, or null when there is none, which is what makes the
 * main-warehouse route mean the main warehouse: without that overwrite a body carrying
 * `branchId` would redirect a POST addressed to the warehouse onto some other branch's
 * shelf, and the service — which only compares what it is handed — would agree.
 *
 * Body keys are camelCase, matching the contract and the `$data` shape frozen on
 * InventoryServiceInterface; responses stay snake_case.
 */
class StoreInventoryItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $branchId = $this->route('branchId');

        $this->merge(['branchId' => $branchId !== null ? (int) $branchId : null]);
    }

    public function rules(): array
    {
        return [
            // Null on the main-warehouse route, and never the body's own value. A
            // present value must equal the caller's branch; that is a 403 from the
            // service, not a validation error, because it is an authorisation rule
            // (spec §4.1).
            'branchId' => ['nullable', 'integer', 'exists:branches,id'],
            'title' => ['required', 'string', 'max:255'],
            // Optional: an existing code stocks the catalogue row that already carries
            // it, and an absent one is generated from the row id. alpha_dash matches
            // every code the catalogue issues and keeps arrays out of the lookup.
            'code' => ['nullable', 'alpha_dash', 'max:64'],
            'category' => ['required', 'string', 'max:255'],
            'unitCostUSD' => ['nullable', 'numeric', 'min:0'],
            // Nullable rather than defaulted: the column is nullable because "free" and
            // "not for sale" are different facts.
            'unitPriceUSD' => ['nullable', 'numeric', 'min:0'],
            'isReturnable' => ['nullable', 'boolean'],
            // The opening count. Zero is legitimate — a branch that stocks an item and
            // is waiting on the first delivery — so this is min:0, not min:1.
            'quantity' => ['nullable', 'integer', 'min:0'],
            'minQuantity' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
