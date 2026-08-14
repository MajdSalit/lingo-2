<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TreasuryClosureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'closure_date' => $this->closure_date?->toDateString(),
            'expected_syp_new' => (float) $this->expected_syp_new,
            'actual_syp_new' => (float) $this->actual_syp_new,
            'discrepancy_syp_new' => (float) $this->discrepancy,
            'notes' => $this->notes,
            'is_locked' => (bool) $this->is_locked,
        ];
    }
}
