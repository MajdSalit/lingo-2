<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `GET /getPayrollDetails/{teacherId}?month=NOV-2025` (spec §5.1). Same `M-Y` month as
 * the list; the uppercase spelling is the contract's, and is accepted as-is.
 */
class GetPayrollDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'month' => ['required', 'string', 'regex:/^[A-Za-z]{3}-\d{4}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'month.regex' => 'The month must look like Nov-2025.',
        ];
    }
}
