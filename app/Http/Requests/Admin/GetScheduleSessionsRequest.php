<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `GET /getScheduleSessions?date=YYYY-MM-DD` (spec §5.4).
 *
 * The date is required, not defaulted to today: the schedule screen always sends the
 * day it is displaying, and silently answering "today" for a malformed date would show
 * the wrong day's sessions without saying so.
 *
 * Authorization is `auth:sanctum` only, like every endpoint in this phase (spec §7).
 */
class GetScheduleSessionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
