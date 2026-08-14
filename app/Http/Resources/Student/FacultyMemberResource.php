<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FacultyMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->employee?->user?->full_name,
            'role' => $this->employee?->job_title ?? 'Instructor',
            'bio' => 'Experienced instructor at Linguaphone.',   // TODO: Calculate dynamically later
            // Derived from the languages of the courses they teach.
            'languages' => $this->whenLoaded('courses',
                fn () => $this->courses->pluck('language.name')->filter()->unique()->values(), []),
            'image' => $this->employee?->user?->profile_image,
            'bg_color' => '#FEF3C7',                             // TODO: Calculate dynamically later
        ];
    }
}
