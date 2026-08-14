<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTreasuryClosureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Scoped to the caller's own branch. A bare exists: rule let an accountant name
        // ANOTHER branch's treasury and permanently burn that drawer's
        // UNIQUE(treasury_id, closure_date) slot for the day, after which the branch
        // that actually owns the drawer could never close it. Fails closed: a user with
        // no branch matches nothing.
        $branchId = $this->user()?->employee?->branch_id;

        return [
            'treasury_id' => [
                'required', 'integer',
                Rule::exists('main_treasuries', 'id')->where('branch_id', $branchId),
            ],
            'closure_date' => ['required', 'date'],
            'actual_syp_new' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
