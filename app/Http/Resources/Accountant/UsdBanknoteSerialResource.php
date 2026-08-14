<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UsdBanknoteSerialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->student?->user;

        return [
            'id' => $this->id,
            'serial_number' => $this->serial_number,
            'denomination' => (float) $this->denomination,
            'student_id' => $this->student_id,
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            'student_code' => $this->student?->student_code,
            'transaction_id' => $this->treasury_log_id,
            'received_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
