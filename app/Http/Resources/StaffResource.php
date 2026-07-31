<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->whenLoaded('user');
        
        // Safely construct the full name
        $fullName = $user ? trim("{$user->first_name} {$user->middle_name} {$user->last_name}") : 'Unknown';
        $fullName = preg_replace('/\s+/', ' ', $fullName);

        // Best Practice: Fetch the assigned system role first. 
        // If they don't have one in the pivot table, fallback to the job_title string.
        $role = 'Unassigned';
        if ($user && $user->roles->isNotEmpty()) {
            $role = $user->roles->first()->name;
        } elseif ($this->job_title) {
            $role = $this->job_title;
        }

        return [
            'name'   => $fullName,
            'role'   => $role,
            'email'  => $user->email ?? '',
            'status' => $this->status,
        ];
    }
}