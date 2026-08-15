<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class ActionPayrollAdvanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Only these two verbs. 'approve' moves money out of the drawer, so anything
            // unrecognised must be refused rather than defaulted into a rejection.
            'action' => ['required', 'in:approve,reject'],
        ];
    }
}
