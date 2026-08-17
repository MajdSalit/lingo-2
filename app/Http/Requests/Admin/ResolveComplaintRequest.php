<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `PATCH /resolveComplaint/{id}` (spec §5.3).
 *
 * The contract speaks Title Case; the column is an enum of lowercase values. The four
 * names are pinned here so an unknown status is a 422 rather than a database error —
 * the service lowercases the accepted value before writing.
 */
class ResolveComplaintRequest extends FormRequest
{
    /**
     * No role check. Authorization across this API is auth:sanctum only and is the
     * subject of the next phase (spec §7).
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:Pending,Investigating,Resolved,Dismissed'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.in' => 'A complaint is Pending, Investigating, Resolved or Dismissed.',
        ];
    }
}
