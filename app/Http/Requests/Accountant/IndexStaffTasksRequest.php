<?php

namespace App\Http\Requests\Accountant;

use App\Enums\TaskStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The one filter on the task list.
 *
 * Here for the cache at least as much as for the query, the same reason
 * IndexShipmentsRequest and IndexAuditLogsRequest exist: `status` is interpolated straight
 * into the page's cache key (spec §5), so without a bound on it any caller could mint an
 * unbounded number of Redis entries, one per distinct junk value, and inflate a key to
 * whatever length they liked. Validation makes the key's alphabet finite.
 *
 * It also turns a typo into an answer: an unrecognised status would otherwise return an
 * empty page, which reads as "you have no tasks" rather than "there is no such status".
 *
 * `direction` arrived with v4 (spec §2.1) and is bounded here for the same two reasons.
 * It has no enum: there is no column behind it — it chooses which of two predicates the
 * service applies, `branch_id` or `sender_employee_id`. Absent means `incoming`, which is
 * exactly what this endpoint answered for three phases, and that default is a
 * compatibility guarantee rather than a convenience.
 */
class IndexStaffTasksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(TaskStatus::values())],
            'direction' => ['nullable', Rule::in(['incoming', 'sent'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
