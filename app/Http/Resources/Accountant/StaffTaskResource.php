<?php

namespace App\Http\Resources\Accountant;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Employee;
use App\Models\StaffTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One task in the accountant's inbox.
 *
 * `sender_name` is assembled from first/middle/last — **`users` has no `name` column**,
 * and reading `->name` is the documented way to put a null in front of the accountant
 * (PayrollService and the payroll blade both still do it). The full_name accessor on User
 * is that assembly, and AuditLogResource reads it the same way.
 *
 * `sender_role` comes from `roles` through `role_user`, which hangs off the USER rather
 * than the employee — the contract's example value is `teacher`, and this schema has no
 * other place to answer that from. The stored name is reported verbatim (`Teacher`), not
 * lowercased: it is data out of a table, and folding its case would report a role the
 * `roles` table does not contain.
 *
 * The relations are loaded by StaffFeedService with the branch scope taken off and
 * withTrashed() on, because Employee carries BelongsToBranch and both it and User
 * soft-delete — a task outlives the person who raised it, and the feed still has to say
 * who asked.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin StaffTask
 */
class StaffTaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sender = $this->sender;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'title' => $this->title,
            'description' => $this->description,
            'sender_employee_id' => $this->sender_employee_id,
            'sender_name' => $this->personName($sender),
            'sender_role' => $sender?->user?->roles->first()?->name,
            // Null means the task is addressed to the whole branch, not that it is
            // awaiting triage — see the migration.
            'assignee_employee_id' => $this->assignee_employee_id,
            'assignee_name' => $this->personName($this->assignee),
            // What the sender actually TYPED, kept beside the id this API resolved it to
            // (spec §3.1). They can disagree — a recipient with no `employees` row leaves
            // the id null and the name intact — and the pair is the record of that.
            'recipient_name' => $this->recipient_name,
            'recipient_role' => $this->recipient_role,
            'due_date' => $this->due_date?->toDateString(),
            // The model casts both columns to enums; the contract sends the strings.
            'priority' => $this->priority instanceof TaskPriority ? $this->priority->value : $this->priority,
            'status' => $this->status instanceof TaskStatus ? $this->status->value : $this->status,
            'completed_at' => $this->completed_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }

    /** Null for an unassigned task, and for one whose employee row was hard-deleted. */
    private function personName(?Employee $employee): ?string
    {
        return $employee?->user?->full_name ?: null;
    }
}
