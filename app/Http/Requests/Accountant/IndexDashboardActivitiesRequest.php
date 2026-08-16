<?php

namespace App\Http\Requests\Accountant;

use App\Enums\AuditAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for the dashboard's activity feed.
 *
 * The same two reasons IndexAuditLogsRequest gives, over the same table. `action` reaches
 * a cache key, so it must have a finite alphabet — and an unrecognised action would
 * otherwise return an empty page, which reads as "nobody ever did that" rather than
 * "there is no such action", the worst possible answer to give somebody looking at an
 * audit trail.
 *
 * There is no `userId` filter here, unlike the audit-log request: this is a landing page,
 * not an investigation tool, and `GET /system/audit-logs` is the endpoint that already
 * answers "what did this person do".
 */
class IndexDashboardActivitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['nullable', Rule::in(AuditAction::values())],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
