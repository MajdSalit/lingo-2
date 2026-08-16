<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The receiving branch's assertion that a waybill arrived (spec §2.10).
 *
 * shipment_id is null whenever the typed tracking number matched nothing — the clerk is
 * reading off paper that can reach the counter before the shipment row does, and the
 * number is kept either way so the two can be reconciled later.
 *
 * No BelongsToBranch (Phase 2 §2.2); the branch predicate is written by hand.
 */
class ShipmentReceiptConfirmation extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'tracking_no', 'shipment_id', 'branch_id',
        'destination_branch', 'carrier', 'notes', 'confirmed_by',
    ];

    /** Null until the tracking number matches a shipment. */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** The branch that confirmed receipt — the receiving end, not the source. */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'confirmed_by');
    }
}
