<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseAttendanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'date' => $this->session_date?->toDateString(),
            'topic' => $this->lessonPlan?->teacher?->employee?->user?->full_name,
            'status' => $this->attended,
        ];
    }
}
