<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EnrolledCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $course = $this->course;
        $sessions = (int) ($course->session_count ?? 0);

        return [
            'id' => $course?->id,
            'title' => $course?->course_name,
            'level' => $course?->level?->name,
            'level_color' => '#8B5CF6',                      // TODO: Calculate dynamically later
            'schedule' => 'Tue & Thu, 4:00 PM - 6:00 PM',    // TODO: Calculate dynamically later
            'instructor' => $course?->teachers->first()?->employee?->user?->full_name,
            // Real: attended sessions over the course's total. Guarded against a course
            // with session_count 0, which would divide by zero.
            'progress' => $sessions > 0
                ? round(((int) $this->total_attended_sessions) / $sessions, 2)
                : 0,
            'image' => null,                                 // TODO: Calculate dynamically later
        ];
    }
}
