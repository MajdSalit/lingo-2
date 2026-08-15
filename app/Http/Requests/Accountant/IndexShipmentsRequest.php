<?php

namespace App\Http\Requests\Accountant;

use App\Enums\ShipmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for the shipment board.
 *
 * This exists for the cache more than for the query. `status` is interpolated straight
 * into the page's cache key (spec §5.1), so without a bound on it any caller could inflate
 * a Redis key to whatever length they liked, one entry per distinct junk value. Validation
 * makes the key's alphabet finite.
 *
 * It also turns a typo into an answer: an unrecognised status used to return an empty page,
 * which reads as "no shipments" rather than "no such status".
 */
class IndexShipmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(ShipmentStatus::values())],
            'branchId' => ['nullable', 'integer', 'exists:branches,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
