<?php

namespace App\Http\Resources\Student;

use App\Enums\DayOfWeek;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentWorkingHoursResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // `day` is cast to DayOfWeek on the model but stays a string from a raw query.
        $dayName = $this->day instanceof DayOfWeek ? $this->day->value : $this->day;

        return [
            'day' => $dayName,
            'open' => ! $this->is_closed,
            'hours' => $this->is_closed
                ? 'CLOSED'
                : substr((string) $this->open_hour, 0, 5).' - '.substr((string) $this->close_hour, 0, 5),
        ];
    }
}
