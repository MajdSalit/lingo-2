<?php

namespace App\Http\Resources\Admin;

use App\Models\RegistrationReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of `registration_receipts` in the contract's vocabulary (spec §5.5).
 *
 * The column names and the contract names disagree throughout — `receivedAmount` is
 * `paid_amount_usd`, `totalDue` is `total_amount_usd`, `dueDate` is `next_due_date` — so
 * this class is the whole translation layer and the service never speaks contract.
 *
 * @mixin RegistrationReceipt
 */
class AdminReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $enrolment = $this->studentCourse;
        $user = $enrolment?->student?->user;

        return [
            'receiptId' => $this->code,
            // `users` has no `name` column — built from its three parts, middle name
            // dropped when null so the result never carries a double space.
            'studentName' => $user
                ? implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name]))
                : null,
            'course' => $enrolment?->course?->course_name,
            'receivedAmount' => (float) $this->paid_amount_usd,
            'totalDue' => (float) $this->total_amount_usd,
            // SYP always, like every other money figure on this surface (global
            // constraint / spec §1 decision 8). The columns keep their historical
            // `_usd` suffix from Phase 4; the currency answered here does not follow it.
            'currency' => 'SYP',
            'dueDate' => $this->next_due_date?->toDateString(),
            // Title-cased from the enum: the contract writes "Pending", the column
            // stores "pending".
            'status' => ucfirst($this->status?->value ?? ''),
            'notes' => $this->notes,
        ];
    }
}
