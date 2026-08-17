<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `GET /getPayroll?month=Nov-2025&role=Teacher` (spec §5.1).
 *
 * `month` is the project's `M-Y` form. The regex is case-insensitive because the
 * contract's own examples disagree with each other — the list sends `Nov-2025`, the
 * details example `NOV-2025` — and the service lowercases before parsing.
 */
class GetAdminPayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'month' => ['required', 'string', 'regex:/^[A-Za-z]{3}-\d{4}$/'],
            'role' => ['required', 'string', 'in:Teacher,Employee'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'month.regex' => 'The month must look like Nov-2025.',
        ];
    }
}
