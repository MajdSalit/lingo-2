<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `PUT /editAnnouncement/{id}` (spec §5.3).
 *
 * `content` is the contract's name for the `description` column, and `date` is the
 * posting date, which the table keeps in `created_at` — there is no date column.
 */
class UpdateAnnouncementRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date'],
            // Accepted and ignored: `status` is derived from soft-delete state and the
            // date (see AnnouncementResource), not stored. Refused rather than silently
            // dropped if it says anything the derivation could never produce.
            'status' => ['sometimes', 'string', 'in:Active,Inactive'],
            'content' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.in' => 'An announcement is either Active or Inactive.',
        ];
    }
}
