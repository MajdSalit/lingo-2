<?php

namespace App\Http\Requests\Student;

use App\Enums\SessionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BookSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The CDC sends `type: "virtual" | "physical"` and an Arabic-formatted time
     * ("10:00 صباحاً"). The column's enum is ['virtual','on-site'] and the time has to
     * be parseable, so the API takes `session_type` and a 24-hour `time`.
     */
    public function rules(): array
    {
        return [
            'course_id' => 'required|integer|exists:courses,id',
            'instructor_id' => 'required|integer|exists:teachers,id',
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'time' => 'required|date_format:H:i',
            'session_type' => ['required', Rule::in(SessionType::values())],
        ];
    }
}
