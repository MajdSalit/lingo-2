<?php

namespace App\Http\Resources\Accountant;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps an Employee row, but reports the *user* id: /accountant/users is a list
 * of people, and the id the frontend carries around elsewhere is users.id.
 *
 * full_name is assembled here on purpose — `users` has no `name` column.
 *
 * @mixin Employee
 */
class StaffUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->user;
        $branch = $this->branch;

        $fullName = $user
            ? preg_replace('/\s+/', ' ', trim("{$user->first_name} {$user->last_name}"))
            : null;

        return [
            'id' => $user?->id,
            'full_name' => $fullName,
            'job_title' => $this->job_title,
            'branch_id' => $this->branch_id,
            'branch_name' => $branch?->name,
        ];
    }
}
