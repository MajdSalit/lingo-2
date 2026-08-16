<?php

namespace App\Http\Resources\Accountant;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One card on the dashboard's recent-activity feed — an `audit_logs` row (spec §2.8),
 * never anything of its own.
 *
 * Deliberately NOT AuditLogResource. That one is the auditor's view and carries
 * `ip_address` and the full `metadata` blob; this is a card on a landing page, and
 * putting an IP address on it would leak into a screenshot every time somebody
 * photographs their dashboard.
 *
 * `time` is the mock's relative string, rendered SERVER-SIDE in Arabic (`منذ 10 دقائق`)
 * because the mock renders it that way. Carbon's `ar` locale produces exactly that
 * string; it is set per instance rather than on the app, which matters under Octane —
 * a global App::setLocale() would leak into the next request on the same worker.
 * `created_at` travels next to it so a client that would rather format its own has the
 * timestamp.
 *
 * `user_name` is assembled from the accessor on purpose — `users` has no `name` column,
 * only first/middle/last, and reading `->name` is a documented way to get null here.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin AuditLog
 */
class DashboardActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->full_name,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            // The model casts the column to the enum; the contract sends the string.
            'action' => $this->action instanceof AuditAction ? $this->action->value : $this->action,
            'entity_name' => $this->entity_name,
            'entity_id' => $this->entity_id,
            // 'منذ 10 دقائق'. locale() on the copy, never App::setLocale(): this app runs
            // under RoadRunner and a globally set locale outlives the request that set it.
            'time' => $this->created_at?->copy()->locale('ar')->diffForHumans(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
