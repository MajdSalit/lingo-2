<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CreateStudentNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        // Strictly enforce that the user is an employee and has the admin role
        return $user && $user->employee && $user->roles()->where('name', 'admin')->exists();
    }

    public function rules(): array
    {
        return [
            // The frontend CDC sends 'note', so we validate 'note'
            'note' => 'required|string|max:2000',
        ];
    }
}
