<?php

namespace App\Models;

use App\Enums\InventoryStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much of one item one location holds.
 *
 * No SoftDeletes: a stock row at zero is meaningful (the branch stocks this item and has
 * run out) and is the row the next delivery increments.
 */
class InventoryStock extends Model
{
    use HasFactory;

    protected $fillable = ['inventory_item_id', 'branch_id', 'quantity', 'min_quantity'];

    protected $casts = [
        'quantity' => 'integer',
        'min_quantity' => 'integer',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The one place the derived status is computed, so the two stock endpoints and the
     * reconciliation view cannot drift apart. Never stored — see the migration.
     */
    public function getStatusAttribute(): InventoryStatus
    {
        return match (true) {
            $this->quantity <= 0 => InventoryStatus::OUT_OF_STOCK,
            $this->quantity <= $this->min_quantity => InventoryStatus::LOW_STOCK,
            default => InventoryStatus::IN_STOCK,
        };
    }
}
