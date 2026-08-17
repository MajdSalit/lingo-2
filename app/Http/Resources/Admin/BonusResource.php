<?php

namespace App\Http\Resources\Admin;

use App\Models\EmployeeLedger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeLedger
 */
class BonusResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->employee?->user;

        return [
            'bonusId' => $this->id,
            // User has no `name` column — build it. array_filter drops a null middle name
            // so the result never carries a double space.
            'employeeName' => $user
                ? implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name]))
                : null,
            'role' => $this->employee?->job_title,
            'amount' => (float) $this->amount,
            // SYP always. The contract example says USD; spec §1 decision 8 overrides it.
            'currency' => 'SYP',
            'date' => ($this->bonus_date ?? $this->created_at)?->toIso8601ZuluString(),
            'reason' => $this->description,
            'actions' => [
                'editUrl' => config('app.url')."/api/editBonus/{$this->id}",
                'deleteUrl' => config('app.url')."/api/deleteBonus/{$this->id}",
            ],
        ];
    }
}
