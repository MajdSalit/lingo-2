<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollAdvanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Exactly one of the two sides is set, so the name comes from whichever it is.
        $user = $this->employee?->user ?? $this->teacher?->employee?->user;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'employee_id' => $this->employee_id,
            'teacher_id' => $this->teacher_id,
            // User has no `name` column — only first/middle/last.
            'recipient_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            'amount_syp_new' => (float) $this->amount,
            'reason' => $this->reason,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'requested_by' => $this->requested_by,
            'actioned_by' => $this->actioned_by,
            'actioned_at' => $this->actioned_at?->toDateTimeString(),
            'date' => $this->created_at?->toDateString(),
        ];
    }
}
