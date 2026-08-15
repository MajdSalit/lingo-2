<?php

namespace App\Models;

use App\Enums\InventoryAdjustmentType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the append-only movement ledger.
 *
 * No SoftDeletes and no delete path anywhere in the code: a wrong movement is corrected
 * with an opposing movement, the same way a treasury mistake is corrected with a
 * reversing entry rather than a delete.
 */
class InventoryAdjustment extends Model
{
    use HasFactory;

    protected $fillable = [
        'inventory_item_id', 'branch_id', 'type',
        'quantity_change', 'quantity_before', 'quantity_after',
        'reason', 'shipment_id', 'student_id', 'performed_by',
    ];

    protected $casts = [
        'type' => InventoryAdjustmentType::class,
        'quantity_change' => 'integer',
        'quantity_before' => 'integer',
        'quantity_after' => 'integer',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'performed_by');
    }
}
