<?php

namespace App\Http\Requests\Accountant;

use App\Enums\TreasuryLogType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTreasuryTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transaction_type' => ['required', Rule::in(TreasuryLogType::values())],
            'category' => ['required', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'paid_usd' => ['required_without:paid_syp_new', 'numeric', 'min:0'],
            'paid_syp_new' => ['required_without:paid_usd', 'numeric', 'min:0'],
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
        ];
    }
}
