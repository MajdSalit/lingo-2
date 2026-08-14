<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompletedCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->course?->id,
            'title' => $this->course?->course_name,
            'completed_date' => $this->updated_at?->format('M j, Y'),
            'grade' => 85,                                   // TODO: Calculate dynamically later
            'language' => $this->course?->language?->name,
        ];
    }
}
