<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a shipment. No SoftDeletes: a line removed before dispatch is genuinely
 * gone and the parent's items_value_usd is recomputed without it.
 */
class ShipmentItem extends Model
{
    use HasFactory;

    protected $fillable = ['shipment_id', 'inventory_item_id', 'quantity', 'unit_cost_usd'];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost_usd' => 'decimal:2',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
