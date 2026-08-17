<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/cashbox/handover.
 *
 * ⚠️ INFERRED, NOT CONTRACTED. The Postman entry for this endpoint carries no request
 * body at all; these three fields are this spec's invention, read off the adjacency of
 * GET /finance/accountant-cashbox (spec §8 item 2). Expect them to be reshaped.
 *
 * `currency` is limited to SYP because a handover moves the treasury BALANCE, and both
 * treasury balances are SYP-new. There is nowhere to put a USD leg on either side.
 */
class StoreFundHandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['sometimes', 'string', 'in:SYP'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
