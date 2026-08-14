<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClassSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $course = $this->reservation?->studentCourse?->course;

        return [
            'id' => $this->id,
            'date' => $this->reservation?->session_date?->format('F j, Y'),
            'level' => $course?->level?->name,
            'level_color' => '#8B5CF6',                    // TODO: Calculate dynamically later
            'title' => $course?->course_name,
            'description' => $this->summary,
        ];
    }
}
