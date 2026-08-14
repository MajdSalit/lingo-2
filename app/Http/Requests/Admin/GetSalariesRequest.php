<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class GetSalariesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * These query parameters are validated and passed through, but the service
     * currently ignores them — the salary data is stubbed until the table exists.
     */
    public function rules(): array
    {
        return [
            'page' => 'nullable|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string|max:255',
            'branchId' => 'nullable|integer',
            'role' => 'nullable|string|max:255',
            'sortBy' => 'nullable|string|max:255',
        ];
    }
}
