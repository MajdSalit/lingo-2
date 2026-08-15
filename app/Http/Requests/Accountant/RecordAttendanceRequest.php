<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class RecordAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // exists: only that the session is real. WHOSE session it is cannot be settled
        // here — student_session_reservations carries no branch_id — so the branch check
        // lives in StudentFinanceService::recordAttendance(), which can reach the
        // enrolment the session hangs off.
        return [
            'reservation_id' => ['required', 'integer', 'exists:student_session_reservations,id'],
        ];
    }
}
