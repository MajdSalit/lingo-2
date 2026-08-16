<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for one branch's fines list.
 *
 * This exists for the cache as much as for the query: both values reach the page's cache
 * key (spec §5), so an unbounded `search` is a Redis key any caller could grow at will.
 * `max:100` bounds it, and `status` is pinned to the three the service understands, which
 * turns a typo into an answer instead of an empty page that reads as "no fines were ever
 * levied".
 *
 * The three values are the DERIVED status of spec §3.1 — a fine is paid when
 * `paid_amount >= amount` — and not a column; there is no enum to pin them to.
 */
class IndexStudentFinesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(['all', 'paid', 'unpaid'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
