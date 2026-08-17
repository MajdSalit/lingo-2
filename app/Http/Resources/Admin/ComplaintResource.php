<?php

namespace App\Http\Resources\Admin;

use App\Models\Complaint;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Complaint
 */
class ComplaintResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'complaintId' => $this->id,
            'userName' => $this->fullName($this->complainant),
            'againstName' => $this->fullName($this->accused),
            'subject' => $this->title,
            'description' => $this->description,
            'priority' => $this->titleCase($this->priority),
            'status' => $this->titleCase($this->status),
            'date' => $this->created_at?->toDateString(),
            'resolvedBy' => $this->fullName($this->resolver?->user),
            'resolvedAt' => $this->resolved_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * `User` has NO `name` column — only first/middle/last. array_filter drops an empty
     * middle name so the result never carries a double space.
     */
    private function fullName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name]));
    }

    /**
     * The columns are enums of lowercase values and the contract shows Title Case. The
     * BackedEnum branch is deliberate: the model casts these to plain strings today, and
     * a later PriorityEnum/StatusEnum cast would otherwise start emitting objects here.
     */
    private function titleCase(mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        return $value === null ? null : ucfirst(strtolower((string) $value));
    }
}
