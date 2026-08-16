<?php

namespace App\Http\Requests\Accountant;

use App\Enums\InventoryTxType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for one branch's dispensing log.
 *
 * This exists for the cache as much as for the query: both values reach the page's cache
 * key (spec §5), so an unbounded `search` is a Redis key any caller could grow at will.
 * `max:100` bounds it, and `type` is pinned to the enum plus the contract's `all`, which
 * turns a typo into an answer instead of an empty page that reads as "nothing was ever
 * dispensed".
 */
class IndexInventoryOperationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['nullable', Rule::in([...InventoryTxType::values(), 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
