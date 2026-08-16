<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One `registration_receipts` row: what the student was asked for at registration, and
 * whether the counter has taken it.
 *
 * `remaining_usd` is COMPUTED off the model accessor (`total - paid`) and never stored —
 * the third-number rule Phase 2 §3.5 applied to shipment totals. `required_now_usd` is
 * the figure a collection is strict-matched against, so it is reported plainly: it is the
 * one number a clerk has to type back exactly.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class RegistrationReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $enrolment = $this->studentCourse;
        $student = $enrolment?->student;
        $user = $student?->user;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'branch_id' => $this->branch_id,
            'enrolment_id' => $this->student_course_id,
            'student_id' => $enrolment?->student_id,
            'student_code' => $student?->student_code,
            // `users` has no name column, only first/middle/last.
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            'phone' => $user?->phone_number,
            'course_name' => $enrolment?->course?->course_name,
            'total_amount_usd' => (float) $this->total_amount_usd,
            // The instalment due at this moment — the column this whole table exists for.
            'required_now_usd' => (float) $this->required_now_usd,
            'paid_amount_usd' => (float) $this->paid_amount_usd,
            'remaining_usd' => round($this->remaining_usd, 2),
            'next_due_date' => $this->next_due_date?->toDateString(),
            'status' => $this->status->value,
            'notes' => $this->notes,
            // The contract's `treasuryTransactionId` (spec §2.3). Null while pending.
            'treasury_transaction_id' => $this->treasury_log_id,
            'collected_by' => $this->collected_by,
            'collected_at' => $this->collected_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
