<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A student_course row carrying the remaining_amount and payment_status attributes that
 * StudentFinanceService::dues() derives — neither is a column.
 */
class StudentDuesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->student?->user;

        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'student_code' => $this->student?->student_code,
            // `users` has no name column, only first/middle/last.
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            'phone' => $user?->phone_number,
            'language' => $this->course?->language?->name,
            'level' => $this->course?->level?->name,
            'course_name' => $this->course?->course_name,
            // total_charged and paid_total, not total_price and paid: since Task 6b a
            // fine is its own receivable rather than an inflation of total_price, and
            // these two derived attributes fold the fines back in so that
            // total - paid == remaining_amount still holds on the wire.
            'total_fee_syp_new' => (float) $this->total_charged,
            'paid_amount_syp_new' => (float) $this->paid_total,
            'remaining_amount_syp_new' => (float) $this->remaining_amount,
            'payment_status' => $this->payment_status,
            'due_date' => $this->due_date?->toDateString(),
        ];
    }
}
