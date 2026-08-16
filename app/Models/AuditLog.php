<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One append-only line of the audit trail.
 *
 * `UPDATED_AT = null` rather than `$timestamps = false`: Eloquent keeps stamping
 * created_at on insert — so a freshly created model carries it in memory without a
 * refresh — while never writing updated_at, a column this table does not have. Either
 * idiom keeps the write legal; this one keeps the read honest.
 *
 * There is no update path and no delete path anywhere in the code, and no SoftDeletes —
 * same treatment as InventoryAdjustment, guarded by convention and by a test.
 */
class AuditLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'employee_id', 'branch_id', 'action',
        'entity_name', 'entity_id', 'ip_address', 'metadata',
    ];

    protected $casts = [
        // The covered set is fixed (spec §2.3) and the enum is its single source of
        // truth, so an action nobody declared cannot be written through the model.
        'action' => AuditAction::class,
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * Who has hidden this line from their own dashboard. Read as a NOT EXISTS by the
     * activities feed; it never removes the line itself (spec §2.8).
     */
    public function dismissals(): HasMany
    {
        return $this->hasMany(DashboardActivityDismissal::class);
    }

    /** Null once the actor is hard-deleted; the line itself survives them. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Null for an operation with no branch behind it, such as a console call. */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
