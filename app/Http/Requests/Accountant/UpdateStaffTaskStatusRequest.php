<?php

namespace App\Http\Requests\Accountant;

use App\Enums\TaskStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Acknowledging a task.
 *
 * Every value of the enum is accepted, including the one the task already holds and the
 * ones that walk it backwards: unlike the shipment ladder there is no ordering here to
 * enforce — a task that was marked completed by mistake has to be movable back, and
 * `completed_at` is stamped rather than cleared (see the migration), so nothing is lost by
 * allowing it.
 *
 * The branch rule is NOT a validation rule: whose task this is depends on the row, which
 * validation cannot see, so it is a 403 from the service (spec §4.1).
 */
class UpdateStaffTaskStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(TaskStatus::values())],
        ];
    }
}
