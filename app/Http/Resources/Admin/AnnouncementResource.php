<?php

namespace App\Http\Resources\Admin;

use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Announcement
 */
class AnnouncementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'announcementId' => $this->id,
            'title' => $this->title,
            // There is no date column: the posting date IS created_at (spec §5.3).
            'date' => $this->created_at?->toDateString(),
            'status' => $this->status(),
            'content' => $this->description,
            // A null branch_id is an institute-wide post, readable from every branch.
            'scope' => $this->branch_id === null ? 'Institute' : 'Branch',
        ];
    }

    /**
     * `status` is DERIVED, not stored. `announcements` has no status column and must not
     * grow one: a post is Inactive once it is soft-deleted, or while its date is still in
     * the future (scheduled but not yet live), and Active otherwise. Anyone tempted to
     * add a column should change this method instead — two sources of truth for "is this
     * showing?" is how a deleted announcement ends up on a noticeboard.
     */
    private function status(): string
    {
        if ($this->deleted_at !== null) {
            return 'Inactive';
        }

        return $this->created_at !== null && $this->created_at->isFuture() ? 'Inactive' : 'Active';
    }
}
