<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeductionLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->employee?->user;

        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            // User has no `name` column — only first/middle/last.
            'staff_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            // Stored negative because a deduction takes money off; the sign is kept so
            // the row still reads correctly if it is ever summed with the rest of the ledger.
            'amount_syp_new' => (float) $this->amount,
            'description' => $this->description,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'date' => $this->created_at?->toDateString(),
        ];
    }
}
