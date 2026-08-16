<?php

namespace App\Http\Requests\Accountant;

use App\Enums\StaffNotificationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A notification composed by hand — `POST /notifications` (spec §2.1).
 *
 * No branch is accepted: the feed written to is the caller's own, derived from the
 * authenticated employee, so a body cannot drop a message into another branch's inbox.
 *
 * `targetRole` is deliberately free text rather than a role id (spec §3.1): the sender is
 * addressing a job, and the branch may have no `employees` row holding it today. Bounded
 * in length only, because `roles` is not the alphabet it has to come from.
 *
 * `type` is pinned to App\Enums\StaffNotificationType because the model CASTS that column
 * — an unlisted value inserts cleanly and raises a ValueError the next time the feed is
 * read, which is a 500 on a page nobody would connect to this write. It defaults to
 * `announcement` in the service, which is the case this endpoint exists for.
 *
 * Body keys are camelCase, matching the phase's contract idiom; responses stay snake_case.
 */
class StoreStaffNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            // `message` is a TEXT column, but an unbounded body is still a body.
            'message' => ['required', 'string', 'max:2000'],
            'targetRole' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(StaffNotificationType::values())],
            // What the notification is about, for the client to deep-link. Free-form
            // because the types point at different tables.
            'entityName' => ['nullable', 'string', 'max:255'],
            'entityId' => ['nullable', 'string', 'max:255'],
        ];
    }
}
