<?php

namespace App\Models;

use App\Enums\SupplyRequestStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class InventorySupplyRequest extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code', 'inventory_item_id', 'item_title',
        'source_branch_id', 'target_branch_id',
        'requested_qty', 'approved_qty', 'status',
        'reason', 'rejection_reason',
        'requested_by', 'actioned_by', 'actioned_at',
    ];

    protected $casts = [
        'status' => SupplyRequestStatus::class,
        'requested_qty' => 'integer',
        'approved_qty' => 'integer',
        'actioned_at' => 'datetime',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    /** The branch that fulfils the request — the only one allowed to action it. */
    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    /** The branch that receives the stock — the only one allowed to raise or edit it. */
    public function targetBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'target_branch_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by');
    }

    public function actionedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'actioned_by');
    }

    /** The shipment approval generated, if any. Rejection creates none. */
    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class);
    }
}
