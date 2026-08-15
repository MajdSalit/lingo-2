<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class WithdrawStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // `notes` is accepted for contract compatibility and then discarded: student_course
        // has withdrawal_reason and nothing else to hold free text. It is NOT appended to
        // withdrawal_reason — that column is the stated reason for closing the enrolment
        // and is read back verbatim on the statement.
        return [
            'withdrawal_reason' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
