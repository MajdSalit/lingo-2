<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /addHoliday` (spec §5.4).
 *
 * The contract sends a single `date`; the table stores a `start_date`/`end_date` pair.
 * The service writes the one date to both columns — see ScheduleService::storeHoliday().
 */
class StoreHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'holidayName' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ];
    }
}
