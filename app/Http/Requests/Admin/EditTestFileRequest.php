<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class EditTestFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Identical to AddTestFileRequest except testFile is nullable: on edit all three
     * files are optional, and any file that is not sent keeps its existing value.
     */
    public function rules(): array
    {
        return [
            'test_name' => 'required|string|max:255',
            'language' => 'required|string|exists:languages,name',
            'question_count' => 'required|integer|min:1',
            'duration_minutes' => 'required|integer|min:1',
            'test_file' => 'nullable|file|mimes:pdf,doc,docx|max:10240',
            'answer_file' => 'nullable|file|mimes:pdf,doc,docx|max:10240',
            'media_file' => 'nullable|file|mimes:jpg,jpeg,png,mp3,mp4|max:51200',
        ];
    }
}
