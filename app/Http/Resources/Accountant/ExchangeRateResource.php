<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExchangeRateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->updatedBy?->user;

        return [
            'id' => $this->id,
            'syp_new_rate' => (float) $this->syp_new_rate,
            'notes' => $this->notes,
            'updated_by' => $user
                ? trim("{$user->first_name} {$user->last_name}")
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
