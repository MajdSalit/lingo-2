<?php

namespace App\Http\Resources\Student;

use App\Enums\AttendanceStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookedSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->studentCourse?->course?->course_name,
            'instructor' => $this->lessonPlan?->teacher?->employee?->user?->full_name,
            'date' => $this->session_date?->toDateString(),
            'time' => $this->session_date?->format('H:i'),
            // The column's own value: ['virtual','on-site']. The CDC calls the second
            // one "physical"; the DB spelling is what ships.
            'type' => $this->session_type?->value,
            'status' => $this->status(),
            'location' => null,                        // TODO: Calculate dynamically later
            'zoom_link' => null,                       // TODO: Calculate dynamically later
        ];
    }

    /**
     * The stored state is authoritative now that 'scheduled' exists. The clock is only
     * consulted to split a scheduled session into "upcoming" and "active", which is a
     * presentation distinction the column does not carry.
     */
    private function status(): string
    {
        $attended = $this->attended;
        $when = $this->session_date;

        if ($attended !== AttendanceStatus::SCHEDULED) {
            return match ($attended) {
                AttendanceStatus::ATTENDED => 'completed',
                AttendanceStatus::ABSENT => 'absent',
                AttendanceStatus::CANCELLED => 'cancelled',
                default => 'unknown',
            };
        }

        if ($when === null) {
            return 'upcoming';
        }

        // Within the hour counts as in progress.
        return $when->isFuture() && now()->diffInMinutes($when) > 60 ? 'upcoming' : 'active';
    }
}
