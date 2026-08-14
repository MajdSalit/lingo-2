<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps an array, not a model: bootstrap is a composite of user, branch and rate.
 */
class BootstrapResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $employee = $this->resource['employee'];
        $user = $employee->user;
        $branch = $employee->branch;
        $rate = $this->resource['rate'];

        return [
            'current_user' => [
                'id' => $user->id,
                'full_name' => trim("{$user->first_name} {$user->last_name}"),
                'job_title' => $employee->job_title,
                'branch_id' => $branch?->id,
                'branch_name' => $branch?->name,
            ],
            'current_exchange_rate' => $rate ? [
                'syp_new_rate' => (float) $rate->syp_new_rate,
                'updated_at' => $rate->created_at?->toIso8601String(),
            ] : null,
            'branch_settings' => [
                'require_100_dollar_serial' => (bool) $branch?->require_100_dollar_serial,
            ],
            'server_time' => now()->toIso8601String(),
        ];
    }
}
