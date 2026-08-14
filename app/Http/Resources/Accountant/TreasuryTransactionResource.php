<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TreasuryTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->executedBy?->user;

        return [
            'id' => $this->id,
            'type' => $this->transaction_type instanceof \BackedEnum
                ? $this->transaction_type->value
                : $this->transaction_type,
            'category' => $this->category,
            'title' => $this->title,
            'description' => $this->description,
            'total_amount_syp_new' => (float) $this->amount,
            'payments_breakdown' => [
                'usd' => (float) $this->paid_usd,
                'syp_new' => (float) $this->paid_syp_new,
            ],
            'rate_used' => $this->rate_used !== null ? (float) $this->rate_used : null,
            'reversal_of_id' => $this->reversal_of_id,
            'date' => $this->created_at?->toDateString(),
            'created_by' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
        ];
    }
}
