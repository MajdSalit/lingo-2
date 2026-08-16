<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Collecting a registration instalment — `POST /registration/receipts/{id}/collect`.
 *
 * `amountUSD` is required and carries no `max`: the ceiling is not a validation rule but
 * the receipt's own `required_now_usd`, which this class cannot see, and the service
 * refuses anything but an exact match with the contract's **400** (spec §2.5). Pinning a
 * bound here as well would answer 422 for a figure whose real problem is that it is not
 * the amount asked for.
 *
 * USD only. The receipt is denominated in dollars and strict equality across two
 * currencies at a moving rate is not equality, so there is no SYP-new leg to declare.
 *
 * The cancelled currency's legs are DECLARED so they survive validated() and reach the
 * service, which refuses a non-zero value with a 422 (spec §2.2) rather than dropping it.
 */
class CollectRegistrationReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amountUSD' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Feeds usd_banknote_serials through the payment path.
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
            // Accepted, then refused by the service unless zero.
            'sypOld' => ['nullable', 'numeric'],
            'sypOldAmount' => ['nullable', 'numeric'],
        ];
    }
}
