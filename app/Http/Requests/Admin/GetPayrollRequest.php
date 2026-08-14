<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class GetPayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'month' => ['required', 'string', 'regex:/^[A-Z][a-z]{2}-\d{4}$/'], // e.g. Nov-2025
            'role' => ['required', 'string', 'in:Teacher,Accountant,Secretary,Admin'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
