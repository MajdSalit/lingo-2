<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Head office reporting the transfer — `POST /payroll/consolidated/{period}/funds-transfer`.
 *
 * Required here, unlike the request that precedes it: this is a statement of what was
 * actually sent, and it is stored in its own column precisely so it can differ from what
 * was asked for. Defaulting it to the requested amount would erase the difference the
 * accountant is chasing.
 */
class RecordPayrollFundsTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amountSypNew' => ['required', 'numeric', 'min:0'],
        ];
    }
}
