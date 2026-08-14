<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AddTestFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `status` is deliberately absent — the contract never sends it, the service
     * always creates a placement test as Active.
     */
    public function rules(): array
    {
        return [
            'test_name' => 'required|string|max:255',
            'language' => 'required|string|exists:languages,name',

            // 🛡️ STRICT FOREIGN KEY VALIDATION
            'level_id' => 'required|integer|exists:levels,id',
            'course_id' => 'required|integer|exists:courses,id',

            'question_count' => 'required|integer|min:1',
            'duration_minutes' => 'required|integer|min:1',

            // FILE UPLOADS
            'test_file' => 'required|file|mimes:pdf,doc,docx|max:10240',
            'answer_file' => 'nullable|file|mimes:pdf,doc,docx|max:10240',
            'media_file' => 'nullable|file|mimes:jpg,jpeg,png,mp3,mp4|max:51200',
        ];
    }

    public function messages(): array
    {
        return [
            'level_id.exists' => 'The selected level does not exist in the database.',
            'course_id.exists' => 'The selected course does not exist in the database.',
            'language.exists' => 'The specified language is not supported.',
        ];
    }
}
