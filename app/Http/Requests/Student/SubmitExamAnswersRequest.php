<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class SubmitExamAnswersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** snake_case, unlike the CDC's questionId / selectedOption. */
    public function rules(): array
    {
        return [
            'exam_id' => 'required|integer',
            'answers' => 'required|array|min:1',
            'answers.*.question_id' => 'required|integer|exists:quiz_questions,id',
            'answers.*.selected_option' => 'required|string|max:5',
            'time_taken_seconds' => 'required|integer|min:0',
        ];
    }
}
