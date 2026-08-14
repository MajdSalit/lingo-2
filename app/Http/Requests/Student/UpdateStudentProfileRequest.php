<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStudentProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The CDC sends a single `name` field, but `users` stores first/middle/last, and
     * splitting a free-text name is guesswork — the API takes the parts instead.
     */
    public function rules(): array
    {
        return [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'phone_number' => 'required|string|max:30',
            'avatar' => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
        ];
    }
}
