<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of POST /sendRegistrationReceipt (spec §5.5).
 *
 * Note what is NOT validated here: that `studentName` and `course` name a real enrolment.
 * An `exists` rule cannot express "exactly one live enrolment at the caller's branch",
 * and a rule that matched loosely would let the service pick a row. The resolution lives
 * in AdminReceiptService::matchEnrolment() and throws its own ValidationException, so an
 * ambiguous name still answers 422 — with a message that says which ambiguity it hit.
 */
class SendRegistrationReceiptRequest extends FormRequest
{
    /**
     * No role check. Authorization across this API is auth:sanctum only and is the
     * subject of the next phase (spec §7).
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentName' => ['required', 'string', 'max:255'],
            'course' => ['required', 'string', 'max:255'],
            // 0 is legitimate: a receipt can be raised before anything has been handed
            // over. Negative is not — that would be a refund wearing a receipt's clothes.
            'receivedAmount' => ['required', 'numeric', 'min:0'],
            'totalAmountDue' => ['required', 'numeric', 'min:0.01', 'gte:receivedAmount'],
            'dueDate' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'totalAmountDue.gte' => 'The total due cannot be less than the amount already received.',
        ];
    }
}
