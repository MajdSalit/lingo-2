<?php

namespace App\Http\Resources\Accountant;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of the audit trail.
 *
 * `user_name` is assembled from the accessor on purpose — `users` has no `name` column,
 * only first/middle/last, and reading `->name` is a documented way to get null here.
 *
 * `employee_id` is reported as the raw column and its relation is deliberately NOT
 * loaded: Employee carries BelongsToBranch, whose global scope would silently drop the
 * employee behind a branchless row written by somebody at another branch, turning a
 * present actor into a null one. The user relation carries the identity anyway.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->full_name,
            'employee_id' => $this->employee_id,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            // The model casts the column to the enum; the contract sends the string.
            'action' => $this->action instanceof AuditAction ? $this->action->value : $this->action,
            'entity_name' => $this->entity_name,
            'entity_id' => $this->entity_id,
            'ip_address' => $this->ip_address,
            'metadata' => $this->metadata,
            // created_at only — the table has no updated_at, because a log line is never
            // edited.
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
