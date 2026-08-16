<?php

namespace App\Http\Requests\Accountant;

use App\Enums\TaskPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A task raised by the accountant — `POST /tasks` (spec §2.1).
 *
 * For three phases there was no such endpoint, because tasks arrived from another role's
 * API. v4 makes the accountant a sender, and the recipient arrives the way that contract
 * sends it: a typed NAME and a role, not an employee id. Both are stored as written and
 * the service resolves the name to an `employees` row only when it unambiguously matches
 * one — the named person may have no employee record at all (spec §3.1).
 *
 * No branch and no sender are accepted from the body: both come from the authenticated
 * employee. A body-supplied sender would let anyone raise a task in a colleague's name.
 *
 * Body keys are camelCase, matching the phase's contract idiom; responses stay snake_case.
 */
class StoreStaffTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'recipientName' => ['nullable', 'string', 'max:255'],
            // Free text for the same reason targetRole is: it names a job, not a row.
            'recipientRole' => ['nullable', 'string', 'max:255'],
            // No `after_or_equal:today`: a task can legitimately be logged against a date
            // that has already passed — the deadline was missed and somebody is recording
            // it — and refusing that would be this API inventing a rule the contract has
            // no sign of.
            'dueDate' => ['nullable', 'date'],
            'priority' => ['nullable', Rule::in(TaskPriority::values())],
        ];
    }
}
