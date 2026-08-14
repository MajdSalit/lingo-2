<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class EditWorkingHoursRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'workingHours' => 'required|array|min:1|max:7',
            'workingHours.*.dayOfWeek' => 'required|integer|between:0,6',
            'workingHours.*.isClosed' => 'required|boolean',
            'workingHours.*.openTime' => 'nullable|required_if:workingHours.*.isClosed,false|date_format:H:i:s',
            'workingHours.*.closeTime' => 'nullable|required_if:workingHours.*.isClosed,false|date_format:H:i:s|after:workingHours.*.openTime',
        ];
    }
}
