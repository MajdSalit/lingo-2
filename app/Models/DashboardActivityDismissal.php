<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One accountant hiding one audit line from their own dashboard (spec §2.8).
 *
 * `UPDATED_AT = null` rather than `$timestamps = false`, exactly as AuditLog does it:
 * Eloquent keeps stamping created_at on insert, so a freshly created model carries it
 * without a refresh, while never writing the updated_at column this table does not have.
 *
 * Nothing here touches audit_logs. The line stays; only its place on this employee's feed
 * goes.
 */
class DashboardActivityDismissal extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'audit_log_id'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function auditLog(): BelongsTo
    {
        return $this->belongsTo(AuditLog::class);
    }
}
