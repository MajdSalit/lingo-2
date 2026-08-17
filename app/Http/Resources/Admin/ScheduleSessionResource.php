<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the day schedule (spec §5.4).
 *
 * The resource wraps the array `ScheduleService::sessions()` builds rather than an
 * Eloquent model: two of the fields below are not columns anywhere. `endTime` is
 * `startTime` plus the language's configured session length, and `courseCode` is
 * synthesised from language + level. Both are derived in the service, which is the one
 * place that knows how; this class only fixes the contract's key names and order.
 *
 * `courseCode` is a label, never a key — see ScheduleService::courseCode().
 *
 * @property array<string, mixed> $resource
 */
class ScheduleSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $session = $this->resource;

        return [
            'sessionId' => $session['sessionId'],
            'teacherId' => $session['teacherId'],
            'teacherName' => $session['teacherName'],
            'studentName' => $session['studentName'],
            'courseId' => $session['courseId'],
            'courseName' => $session['courseName'],
            'courseCode' => $session['courseCode'],
            'startTime' => $session['startTime'],
            'endTime' => $session['endTime'],
            'sessionType' => $session['sessionType'],
            'attendance' => $session['attendance'],
        ];
    }
}
