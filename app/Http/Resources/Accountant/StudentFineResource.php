<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One `student_fines` row: what was levied, what has been collected, and whether it is
 * settled.
 *
 * `status` and `remaining_amount_syp_new` are DERIVED, never stored — the third-number
 * rule. A stored status is a column that can disagree with the two it summarises, and
 * this pair is the whole reason `GET /financials/fines?status=` filters on a comparison
 * between columns rather than on a value. **The derivation below and that filter mirror
 * each other term for term**; if they drift, the list says one thing and each row's label
 * says another.
 *
 * `payment_treasury_transaction_id` is the voucher the payment endpoint just wrote, handed
 * over as a set relation. It is deliberately NOT `treasury_log_id`: that column holds the
 * ZERO-CASH LEVY voucher, the record of who imposed the fine, and overwriting it with a
 * receipt would erase that. The key is null on the list, which loads no such relation —
 * read through relationLoaded(), because the accessor would lazy-load one voucher per row.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class StudentFineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $enrolment = $this->studentCourse;
        $student = $enrolment?->student;
        $user = $student?->user;

        $amount = (float) $this->amount;
        $paid = (float) $this->paid_amount;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'enrolment_id' => $this->student_course_id,
            'student_id' => $enrolment?->student_id,
            'student_code' => $student?->student_code,
            // `users` has no name column, only first/middle/last.
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            'phone' => $user?->phone_number,
            'course_name' => $enrolment?->course?->course_name,
            'reason' => $this->reason,
            'amount_syp_new' => $amount,
            'paid_amount_syp_new' => $paid,
            'remaining_amount_syp_new' => round($amount - $paid, 2),
            'status' => $paid >= $amount ? 'paid' : 'unpaid',
            // Stamped only on settlement, so it never sits beside status 'unpaid'.
            'paid_at' => $this->paid_at?->toDateTimeString(),
            // The voucher that RECORDED THE LEVY, zero-cash. Null for a fine raised
            // before that link existed, or one whose voucher has since been deleted.
            'levy_treasury_transaction_id' => $this->treasury_log_id,
            'payment_treasury_transaction_id' => $this->relationLoaded('paymentLog')
                ? $this->paymentLog?->id
                : null,
            'issued_by' => $this->issued_by,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
