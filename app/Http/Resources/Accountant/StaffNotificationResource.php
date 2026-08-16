<?php

namespace App\Http\Resources\Accountant;

use App\Enums\StaffNotificationType;
use App\Models\StaffNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of the branch's staff feed.
 *
 * `is_read` is derived rather than stored — `read_at` records WHEN, per `student_alerts`,
 * and the frontend wants the boolean. Both are reported so a client can show either.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin StaffNotification
 */
class StaffNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            // The model casts the column to the enum; the contract sends the string.
            'type' => $this->type instanceof StaffNotificationType ? $this->type->value : $this->type,
            'title' => $this->title,
            'message' => $this->message,
            // What the notification is about, for the client to deep-link. Free-form,
            // because the two types point at different tables.
            'entity_name' => $this->entity_name,
            'entity_id' => $this->entity_id,
            // Free text naming the job this was addressed to, null on every notification
            // the system generates for itself — those are branch-wide (spec §3.1).
            'target_role' => $this->target_role,
            'is_read' => $this->read_at !== null,
            'read_at' => $this->read_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
