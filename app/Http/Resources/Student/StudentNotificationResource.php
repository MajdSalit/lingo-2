<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => 'Academic Updates',              // TODO: Calculate dynamically later
            'icon' => 'edit_note',                         // TODO: Calculate dynamically later
            'title' => 'Notification',                     // TODO: Calculate dynamically later
            // student_alerts holds only the text and read_at; the human-friendly age
            // is computed rather than stored.
            'time' => $this->created_at?->diffForHumans(),
            'description' => $this->alert,
            'read' => $this->read_at !== null,
        ];
    }
}
