<?php

namespace App\Http\Resources\Admin;

use App\Enums\DayOfWeek;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkingHourResource extends JsonResource
{
    /** Inverse of WorkingHoursService::DAY_INDEX — the contract numbers Sunday as 0. */
    private const DAY_NUMBER = [
        'Sunday' => 0, 'Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3,
        'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6,
    ];

    public function toArray(Request $request): array
    {
        // `day` is cast to DayOfWeek on the model, but stays a string when the row
        // comes back from a raw query.
        $dayName = $this->day instanceof DayOfWeek ? $this->day->value : $this->day;

        return [
            'dayOfWeek' => self::DAY_NUMBER[$dayName],
            'dayName' => $dayName,
            'openTime' => $this->open_hour,
            'closeTime' => $this->close_hour,
            'isClosed' => (bool) $this->is_closed,
        ];
    }
}
