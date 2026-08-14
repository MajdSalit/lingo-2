<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentProfileResource extends JsonResource
{
    public function __construct($resource, private readonly int $completedCount = 0)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->full_name,
            'email' => $this->email,
            'phone' => $this->phone_number,
            'avatar' => $this->profile_image,
            'level' => 'Level B2 - Advanced',              // TODO: Calculate dynamically later
            'courses_completed' => $this->completedCount,
        ];
    }
}
