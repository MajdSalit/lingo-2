<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreLanguageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Set to true for now, handle authorization via middleware/roles
    }

    public function rules(): array
    {
        return [
            // Must be a string, max 255 chars, and completely unique in the 'languages' table
            'name' => 'required|string|max:255|unique:languages,name',
            'levels_number' => 'required|Integer',
            'courses_number' => 'required|Integer',
        ];
    }
}
