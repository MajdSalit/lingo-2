<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SessionInstructorResource extends JsonResource
{
    /** Wraps a TeacherCourse pivot row, so the teacher hangs off ->teacher. */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->teacher_id,
            'name' => $this->teacher?->employee?->user?->full_name,
        ];
    }
}
