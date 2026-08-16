<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One `inventory_operations` row: what went over the counter, to whom, and what was paid.
 *
 * `remaining_stock` is `quantity_after` off the linked ledger row rather than a re-read of
 * `inventory_stocks`, the same choice StudentDeliverableResource makes — the two are
 * written in one transaction, and a re-read would report a quantity some later movement
 * had already changed instead of the result of this call. dispense() sets the relation
 * from the adjustment it just created, so it costs no query; the operations LIST does not
 * load it, and the key is null there — read through relationLoaded() rather than through
 * the accessor, because the accessor would lazy-load one ledger row per line of the page.
 *
 * `recipient_name` is echoed from the row, never rebuilt from `student`: the whole point
 * of this table is that the recipient may be a teacher or an administrator with no row to
 * read a name from (spec §2.4), and a student who has since been renamed was still handed
 * the item under the name the clerk typed.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class InventoryOperationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'branch_id' => $this->branch_id,
            // The catalogue id, as everywhere else in this folder.
            'item_id' => $this->inventory_item_id,
            'item_code' => $this->item?->code,
            'item_title' => $this->item?->title,
            'quantity' => (int) $this->quantity,
            'tx_type' => $this->tx_type->value,
            'recipient_category' => $this->recipient_category->value,
            'recipient_name' => $this->recipient_name,
            'academic_id' => $this->academic_id,
            // Null when the recipient was not a student, and also when the typed academic
            // id matched nothing — the free text above is the record either way.
            'student_id' => $this->student_id,
            'amount_usd' => (float) $this->amount_usd,
            'amount_syp_new' => (float) $this->amount_syp_new,
            // The contract's `treasuryTransactionId` (spec §2.3). Null on an issue or a
            // return, which move stock and no money.
            'treasury_transaction_id' => $this->treasury_log_id,
            'inventory_adjustment_id' => $this->inventory_adjustment_id,
            'remaining_stock' => $this->relationLoaded('adjustment') && $this->adjustment
                ? (int) $this->adjustment->quantity_after
                : null,
            'performed_by' => $this->performed_by,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
