<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RemovedUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'userId' => $this->id,                  // PK, per the agreed identifier decision
            // middle_name may be blank, so collapse any doubled spaces
            'name' => trim(preg_replace('/\s+/', ' ',
                "{$this->first_name} {$this->middle_name} {$this->last_name}")),
            'email' => $this->email,
            'role' => $this->roles->first()?->name,   // real seeded role, not the example's "Staff"
            'actions' => ['activateUrl' => url("/api/activateRemovedUser/{$this->id}")],
        ];
    }
}
