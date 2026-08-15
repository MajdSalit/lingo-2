<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A shelf count, and the decision of whether to make stock agree with it now.
 *
 * `apply` is the documented superset of spec §2.7 and is deliberately NOT `required`: the
 * contract's body never sends it and its success example reports an item that was
 * adjusted, so the default is true and the default path is byte-identical to the
 * contract. Sending `false` records the counts and leaves them open, which is the only
 * thing that gives GET /inventory/reconciliation anything to return.
 */
class ApplyReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Must equal the caller's own branch; that is a 403 from the service, not a
            // validation error, because it is an authorisation rule (spec §2.2).
            'branchId' => ['required', 'integer', 'exists:branches,id'],
            'apply' => ['nullable', 'boolean'],
            // A count of nothing is not a count. An empty body would otherwise answer 200
            // with adjusted_items_count 0 and read as a successful reconciliation.
            'items' => ['required', 'array', 'min:1'],
            // An integer id or a catalogue code, as everywhere else (spec §2.6).
            'items.*.itemId' => ['required', 'alpha_dash'],
            // What is really on the shelf, so never negative — and 0 is a legitimate
            // count, which is why this is min:0 and not min:1.
            'items.*.countedQty' => ['required', 'integer', 'min:0'],
        ];
    }
}
