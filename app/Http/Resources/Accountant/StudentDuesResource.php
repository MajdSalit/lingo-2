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
            'total_fee_syp_new' => (float) $this->total_price,
            'paid_amount_syp_new' => (float) $this->paid,
            'remaining_amount_syp_new' => (float) $this->remaining_amount,
            'payment_status' => $this->payment_status,
            'due_date' => $this->due_date?->toDateString(),
        ];
    }
}
