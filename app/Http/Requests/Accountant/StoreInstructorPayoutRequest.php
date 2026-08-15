<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class StoreInstructorPayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // A payout crosses the counter in either currency or both, so neither leg is
            // required on its own — but one of them has to be there. min:0 keeps a
            // negative leg from forging a credit out of a debit; the service re-checks it
            // because other callers reach record() without passing through here.
            'paid_usd' => ['required_without:paid_syp_new', 'numeric', 'min:0'],
            'paid_syp_new' => ['required_without:paid_usd', 'numeric', 'min:0'],
            'period_start_date' => ['required', 'date'],
            'period_end_date' => ['required', 'date', 'after_or_equal:period_start_date'],
        ];
    }
}
