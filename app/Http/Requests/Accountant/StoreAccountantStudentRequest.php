<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAccountantStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // course_id is scoped to the caller's own branch, the same way
        // StoreTreasuryClosureRequest scopes treasury_id: a bare exists: rule let an
        // accountant enrol a student in ANOTHER branch's course while the enrolment row
        // recorded their own branch_id — a row neither branch's queries could reconcile.
        // Fails closed: a user with no branch matches nothing. Soft-deleted courses are
        // excluded; exists: ignores deleted_at on its own.
        $branchId = $this->user()?->employee?->branch_id;

        return [
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            // Required: users.email is NOT NULL and UNIQUE, and the owner ruled that
            // every student carries one. The frontend CDC does not yet collect it.
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone_number' => ['nullable', 'string', 'max:32'],
            'password' => ['nullable', 'string', 'min:8'],
            'residence_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'course_id' => [
                'required', 'integer',
                Rule::exists('courses', 'id')->where('branch_id', $branchId)->whereNull('deleted_at'),
            ],
            'start_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'total_fee_syp_new' => ['required', 'numeric', 'min:0'],
            'initial_payment_syp_new' => ['nullable', 'numeric', 'min:0'],
            'initial_payment_usd' => ['nullable', 'numeric', 'min:0'],
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
        ];
    }
}
