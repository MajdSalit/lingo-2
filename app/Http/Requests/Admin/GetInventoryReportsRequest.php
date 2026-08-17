<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The one query parameter of `GET /getInventoryReports` (spec §5.3).
 *
 * An unknown window is refused rather than quietly treated as Monthly: a report headed
 * "Hourly" that actually covers the month is worse than an error.
 */
class GetInventoryReportsRequest extends FormRequest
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
            'filter' => ['sometimes', 'string', 'in:Daily,Weekly,Monthly,Yearly'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** The contract's default window. */
    public function filter(): string
    {
        return $this->input('filter') ?: 'Monthly';
    }
}
