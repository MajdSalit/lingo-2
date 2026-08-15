<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Handing an item to a student: a certificate, a workbook, or a textbook on loan.
 *
 * Nothing here checks arrears. That gate is spec §2.9's, it lives in the service, and it
 * asks StudentFinanceService for the balance rather than deriving one — a rule expressed
 * as a validation rule would have to re-derive the debt from the request, which is the
 * exact bug Phase 1 shipped.
 *
 * Body keys are camelCase, matching the contract and the `$data` shape frozen on
 * InventoryServiceInterface; responses stay snake_case.
 */
class ClaimDeliverableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Either an integer id or a catalogue code like 'MN-CR-101' (spec §2.6), so
            // the type cannot be pinned here; alpha_dash keeps arrays and punctuation out
            // of the resolver and matches every code the catalogue issues.
            'itemId' => ['required', 'alpha_dash'],
            // Must equal the caller's own branch; that is a 403 from the service, not a
            // validation error, because it is an authorisation rule (spec §2.2).
            'branchId' => ['required', 'integer', 'exists:branches,id'],
            // Optional: the column defaults to 1 and a claim is usually one copy of one
            // thing. Unsigned and non-zero — a claim of nothing is not a handover, and a
            // negative one would be a way to put stock ON the shelf through the door the
            // students walk out of.
            'quantity' => ['sometimes', 'integer', 'min:1'],
            // Only consulted when the item is returnable (spec §2.8); a due date on a
            // certificate is silently ignored rather than refused, because the caller has
            // no way to know from the catalogue which items come back. `after_or_equal`
            // on today rather than `after:now`, so a date-only value for today — which
            // parses to midnight — is still accepted.
            'dueBackAt' => ['sometimes', 'nullable', 'date', 'after_or_equal:today'],
        ];
    }
}
