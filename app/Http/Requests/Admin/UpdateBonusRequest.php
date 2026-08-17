<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBonusRequest extends FormRequest
{
    /**
     * No role check. Authorization across this API is auth:sanctum only and is the
     * subject of the next phase (spec §7) — adding a lone check here would be the
     * third copy of an expression that already exists twice.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'role' => ['required', 'string', 'in:Teacher,Employee'],
            'employeeId' => ['required', 'integer', 'exists:employees,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            // Accepted and ignored: ledgers are SYP-new only (spec §1 decision 8).
            // Refused rather than silently dropped if it says anything else.
            'currency' => ['sometimes', 'string', 'in:SYP'],
            'date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'currency.in' => 'Bonuses are recorded in SYP only.',
        ];
    }
}
