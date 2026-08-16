<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The dashboard overview's one parameter.
 *
 * Here for the cache at least as much as for the query, the same reason
 * IndexAuditLogsRequest exists: `timeframe` is interpolated straight into the page's
 * cache key (spec §5), so without a bound on it any caller could mint an unbounded number
 * of Redis entries, one per distinct junk value, and inflate a key to whatever length
 * they liked.
 *
 * The service normalises an unknown value to `month` as well, because it is also called
 * directly; this turns the same mistake into a 422 for an HTTP caller, which is a better
 * answer than a chart of a period they did not ask for.
 */
class IndexDashboardOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'timeframe' => ['nullable', Rule::in(['week', 'month', 'quarter', 'year'])],
        ];
    }
}
