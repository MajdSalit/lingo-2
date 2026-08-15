<?php

namespace App\Http\Requests\Accountant;

use App\Enums\AuditAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for the audit trail.
 *
 * Here for the cache at least as much as for the query, the same reason
 * IndexShipmentsRequest exists: both filters are interpolated straight into the page's
 * cache key (spec §5), so without a bound on them any caller could mint an unbounded
 * number of Redis entries, one per distinct junk value, and inflate a key to whatever
 * length they liked.
 *
 * It also turns a typo into an answer. An unrecognised action would otherwise return an
 * empty page, which reads as "nobody ever did that" rather than "there is no such
 * action" — the worst possible answer to give somebody auditing.
 *
 * `exists:users,id` passes for a soft-deleted user, which is deliberate: the trail
 * outlives the actor and filtering by a removed employee is a normal thing to want.
 */
class IndexAuditLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['nullable', 'integer', 'exists:users,id'],
            'action' => ['nullable', Rule::in(AuditAction::values())],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
