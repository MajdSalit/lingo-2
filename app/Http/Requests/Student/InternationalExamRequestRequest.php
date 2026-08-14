<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class InternationalExamRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The CDC sends `course_ id` / `id_course`; the API takes a clean snake_case key.
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
