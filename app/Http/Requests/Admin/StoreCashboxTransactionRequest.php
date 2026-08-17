<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/addTransaction — one movement in or out of the admin cashbox (spec §5.2).
 *
 * `amount` is min:0.01, not min:0: a zero-value movement writes a log line claiming the
 * drawer moved when it did not, and a negative one would forge a debit out of a credit.
 */
class StoreCashboxTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transactionType' => ['required', 'string', 'in:Receipt,Payment'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['required', 'string', 'in:SYP,USD'],
            'paymentStatus' => ['sometimes', 'string', 'in:Paid,Unpaid'],
            'date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:500'],
        ];
    }
}
