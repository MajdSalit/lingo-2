<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateInstituteInformationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'instituteName' => 'required|string|max:255',
            'address' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'mobileNumber' => 'required|string|max:30',
            'landlineNumber' => 'nullable|string|max:30',
            'description' => 'nullable|string',
        ];
    }
}
