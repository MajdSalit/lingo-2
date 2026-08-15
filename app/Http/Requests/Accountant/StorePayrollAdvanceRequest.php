<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class StorePayrollAdvanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // An advance goes to a staff member or a teacher, never both — the columns
            // are separate and nullable, so one of the two must be named.
            'employee_id' => ['required_without:teacher_id', 'integer', 'exists:employees,id'],
            'teacher_id' => ['required_without:employee_id', 'integer', 'exists:teachers,id'],
            // gt:0, not min:0 — a zero advance is a treasury voucher for nothing.
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
