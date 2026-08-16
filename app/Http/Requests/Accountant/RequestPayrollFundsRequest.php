<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Asking head office for the month's payroll — `POST /payroll/consolidated/{period}/request-funds`.
 *
 * The amount is OPTIONAL on purpose: omitted, the service asks for what the sheet itself
 * adds up to. A required figure would be the branch retyping a number the service can
 * read, and a retyped total is a third number free to disagree with the two it sums.
 *
 * Body keys are camelCase, matching the phase's contract idiom; responses stay snake_case.
 */
class RequestPayrollFundsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amountSypNew' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
