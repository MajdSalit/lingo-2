<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class StoreStudentPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'paid_usd' => ['required_without:paid_syp_new', 'numeric', 'min:0'],
            'paid_syp_new' => ['required_without:paid_usd', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:1000'],
            'new_due_date' => ['nullable', 'date'],
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
        ];
    }
}
