<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentCertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => 'Certificate of Completion',        // TODO: Calculate dynamically later
            // delivered_at is when they actually got it; fall back to when it was asked for.
            'date' => ($this->delivered_at ?? $this->created_at)?->format('j M, Y'),
        ];
    }
}
