<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recorded shelf count. Open while applied_at is null, which is what
 * GET /inventory/reconciliation lists. No SoftDeletes — a count is evidence.
 */
class InventoryPhysicalCount extends Model
{
    use HasFactory;

    protected $fillable = [
        'inventory_item_id', 'branch_id', 'system_qty', 'counted_qty',
        'counted_by', 'applied_at', 'applied_by',
    ];

    protected $casts = [
        'system_qty' => 'integer',
        'counted_qty' => 'integer',
        'applied_at' => 'datetime',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'counted_by');
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'applied_by');
    }
}
