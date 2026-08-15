<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Editing a request that is still pending. Every field is optional — the contract sends
 * only what changed — so the service applies exactly the keys that arrived.
 *
 * Neither branch is editable: moving a request between branches would change who may act
 * on it, which is a new request, not an edit.
 */
class UpdateSupplyRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'itemId' => ['sometimes', 'alpha_dash'],
            'itemTitle' => ['sometimes', 'string', 'max:255'],
            'requestedQty' => ['sometimes', 'integer', 'min:1'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
