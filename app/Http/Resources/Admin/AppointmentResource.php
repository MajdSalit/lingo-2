<?php

namespace App\Http\Resources\Admin;

use App\Models\ManagerAppointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One manager appointment (spec §5.4).
 *
 * Two of the contract's names differ from the columns: `name` is `appointer_name` and
 * `time` is `appointment_hour`.
 *
 * `type` is the literal string "Interview". `manager_appointments` has no type column,
 * and every example in the contract says Interview — so the value carries no
 * information and must not be read as though it did. Recorded as spec §8 item 3: either
 * the column is missing from the schema or the field is decorative. Do not branch on it.
 *
 * @mixin ManagerAppointment
 */
class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'appointmentId' => $this->id,
            'name' => $this->appointer_name,
            'date' => $this->appointment_date?->toDateString(),
            // `appointment_hour` is a TIME column and reads back as "14:00:00".
            'time' => substr((string) $this->appointment_hour, 0, 5),
            'type' => 'Interview',
            'status' => $this->status?->value,
            'description' => $this->description,
        ];
    }
}
