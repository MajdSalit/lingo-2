<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FeaturedCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'badge' => 'INTENSIVE',                       // TODO: Calculate dynamically later
            'level' => $this->level->name ?? null,
            'title' => $this->course_name,
            'description' => $this->description,
            'duration' => $this->duration.' Weeks',       // TODO: Calculate dynamically later
            'sessions' => $this->session_count.' Sessions',
            'image' => null,                              // TODO: Calculate dynamically later
            'color' => '#8B5CF6',                         // TODO: Calculate dynamically later
            'instructors' => $this->whenLoaded('teachers', fn () => $this->teachers->map(fn ($teacher) => [
                'id' => $teacher->id,
                // `users` has no name column — full_name builds it from first/middle/last.
                'name' => $teacher->employee?->user?->full_name,
                'role' => $teacher->employee?->job_title ?? 'Instructor',  // TODO: Calculate dynamically later
                'image' => $teacher->employee?->user?->profile_image,
            ])->values(), []),
        ];
    }
}
