<?php

namespace App\Models;

use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Shipment extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code', 'inventory_supply_request_id',
        'source_branch_id', 'target_branch_id', 'transfer_type', 'status',
        'shipping_fee_usd', 'items_value_usd', 'items_summary',
        'carrier', 'tracking_no', 'treasury_log_id', 'created_by',
        'dispatched_at', 'delivered_at',
    ];

    protected $casts = [
        'status' => ShipmentStatus::class,
        'transfer_type' => ShipmentTransferType::class,
        'shipping_fee_usd' => 'decimal:2',
        'items_value_usd' => 'decimal:2',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class);
    }

    /** The approval this shipment was generated from, if it was not created directly. */
    public function request(): BelongsTo
    {
        return $this->belongsTo(InventorySupplyRequest::class, 'inventory_supply_request_id');
    }

    /** Where the stock leaves from — the branch that may dispatch it. */
    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    /** Where the stock arrives — the branch that may mark it delivered. */
    public function targetBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'target_branch_id');
    }

    /** The shipping-fee expense booked at dispatch. Null when the fee was zero. */
    public function treasuryLog(): BelongsTo
    {
        return $this->belongsTo(MainTreasuryLog::class, 'treasury_log_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(InventoryAdjustment::class);
    }

    /**
     * What the receiving end says arrived. Plural and independent of `status`: a
     * confirmation does not flip the ladder (spec §2.10), so the two are reconciled
     * against each other rather than one overwriting the other.
     */
    public function receiptConfirmations(): HasMany
    {
        return $this->hasMany(ShipmentReceiptConfirmation::class);
    }

    /**
     * Computed, never stored — a stored total is a third number that can disagree with
     * the two it sums.
     */
    public function getTotalAmountUsdAttribute(): float
    {
        return (float) $this->shipping_fee_usd + (float) $this->items_value_usd;
    }
}
