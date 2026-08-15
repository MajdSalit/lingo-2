<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a student walked out with. No SoftDeletes: `student_deliverables` has no
 * deleted_at column (spec §3.9 lists `timestamps` only, unlike §3.2/§3.4/§3.5 which say
 * `timestamps, softDeletes`), and the row points at an append-only inventory_adjustments
 * entry — soft-deleting the handover while the stock movement it caused still stands is
 * exactly the divergence §2.3 exists to prevent. A returned loan stamps returned_at; it
 * is not deleted.
 */
class StudentDeliverable extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id', 'inventory_item_id', 'branch_id', 'quantity', 'unit_price_usd',
        'claimed_at', 'due_back_at', 'returned_at', 'delivered_by', 'inventory_adjustment_id',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price_usd' => 'decimal:2',
        'claimed_at' => 'datetime',
        'due_back_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'delivered_by');
    }

    /** The stock movement this claim caused. */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(InventoryAdjustment::class, 'inventory_adjustment_id');
    }
}
