<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a student walked out with, as the answer to POST /students/{id}/deliverables/claim.
 *
 * `remaining_stock` is the contract's `remainingStock`, and it is `quantity_after` off the
 * linked ledger row rather than a re-read of `inventory_stocks` — the two are written in
 * the same transaction, and re-reading the stock row would report a quantity a later
 * movement had already changed, which is not the result of the call being answered. The
 * service sets the relation from the adjustment it just created, so this costs no query.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class StudentDeliverableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->student?->user;

        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'student_code' => $this->student?->student_code,
            // `users` has no name column, only first/middle/last.
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            // The catalogue id, as everywhere else in this folder.
            'item_id' => $this->inventory_item_id,
            'item_code' => $this->item?->code,
            'item_title' => $this->item?->title,
            'branch_id' => $this->branch_id,
            'quantity' => (int) $this->quantity,
            'unit_price_usd' => (float) $this->unit_price_usd,
            'is_returnable' => (bool) $this->item?->is_returnable,
            'claimed_at' => $this->claimed_at?->toDateTimeString(),
            // Null for anything that does not come back (spec §2.8).
            'due_back_at' => $this->due_back_at?->toDateTimeString(),
            'returned_at' => $this->returned_at?->toDateTimeString(),
            'delivered_by' => $this->delivered_by,
            'inventory_adjustment_id' => $this->inventory_adjustment_id,
            'remaining_stock' => $this->adjustment ? (int) $this->adjustment->quantity_after : null,
        ];
    }
}
