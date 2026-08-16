<?php

namespace App\Http\Requests\Accountant;

use App\Enums\RegistrationReceiptStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for one branch's registration collection queue.
 *
 * Both values reach the page's cache key (spec §5), so `search` is bounded at 100
 * characters rather than left as a Redis key any caller could grow at will. `status` is
 * pinned to the enum plus the contract's `all`, which turns a typo into an answer instead
 * of an empty page that reads as "nothing is waiting to be collected".
 */
class IndexRegistrationReceiptsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in([...RegistrationReceiptStatus::values(), 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
