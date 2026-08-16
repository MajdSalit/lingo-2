<?php

namespace App\Models;

use App\Enums\InventoryTxType;
use App\Enums\RecipientCategory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One hand-over of stock to a named person, with the money that came with it.
 *
 * No BelongsToBranch, following Phase 2 §2.2: the trait reads the branch off the
 * authenticated caller and is inert whenever there is none, which is how Phase 1 hid real
 * bugs. The branch arrives explicitly and the predicate is written by hand.
 *
 * The row is the record of the operation, not the operation itself — the stock moved
 * through InventoryMovementService and the money through TreasuryService::record(). Both
 * foreign keys point back at what those two wrote.
 */
class InventoryOperation extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'branch_id', 'inventory_item_id',
        'inventory_adjustment_id', 'treasury_log_id',
        'quantity', 'tx_type', 'recipient_category',
        'recipient_name', 'academic_id', 'student_id',
        'amount_usd', 'amount_syp_new', 'performed_by',
    ];

    protected $casts = [
        'tx_type' => InventoryTxType::class,
        'recipient_category' => RecipientCategory::class,
        'quantity' => 'integer',
        'amount_usd' => 'decimal:2',
        'amount_syp_new' => 'decimal:2',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    /** The ledger row this operation caused. Null only if it was ever detached. */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(InventoryAdjustment::class, 'inventory_adjustment_id');
    }

    /** The receipt voucher. Null when nothing was collected. */
    public function treasuryLog(): BelongsTo
    {
        return $this->belongsTo(MainTreasuryLog::class, 'treasury_log_id');
    }

    /**
     * Null for a teacher or an administrator, and also for a student whose academic_id
     * matched nothing — recipient_name is what the operation is reported under either way.
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'performed_by');
    }
}
