<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A catalogue entry. One institute-wide list; the per-location quantities live in
 * `inventory_stocks`.
 *
 * No BelongsToBranch anywhere in this subsystem (spec §2.2): logistics is cross-branch by
 * nature — an approver at the main warehouse actions a request raised by Damascus, and a
 * shipment has two branches — so branch predicates are written by hand instead.
 */
class InventoryItem extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code', 'title', 'category', 'unit_cost_usd', 'unit_price_usd',
        'is_returnable', 'is_active',
    ];

    protected $casts = [
        'unit_cost_usd' => 'decimal:2',
        'unit_price_usd' => 'decimal:2',
        'is_returnable' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function stocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(InventoryAdjustment::class);
    }

    public function supplyRequests(): HasMany
    {
        return $this->hasMany(InventorySupplyRequest::class);
    }

    public function shipmentItems(): HasMany
    {
        return $this->hasMany(ShipmentItem::class);
    }

    public function physicalCounts(): HasMany
    {
        return $this->hasMany(InventoryPhysicalCount::class);
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(StudentDeliverable::class);
    }
}
