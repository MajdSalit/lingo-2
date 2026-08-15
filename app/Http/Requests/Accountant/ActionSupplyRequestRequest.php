<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The fulfiller's decision. Approval generates a shipment, so anything unrecognised is
 * refused rather than defaulted into a rejection — the same reasoning as
 * ActionPayrollAdvanceRequest.
 */
class ActionSupplyRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'in:approve,reject'],
            // Omitted means "send what was asked for". Deliberately not capped at
            // requested_qty: a warehouse shipping a full carton instead of a part one is
            // an operations decision, not a validation failure.
            'approvedQty' => ['nullable', 'integer', 'min:1'],
            // A rejection with no reason is unanswerable by the branch that raised it.
            'rejectionReason' => ['required_if:action,reject', 'string', 'max:1000'],
        ];
    }
}
