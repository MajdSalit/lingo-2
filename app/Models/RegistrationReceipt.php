<?php

namespace App\Models;

use App\Enums\RegistrationReceiptStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What a student was asked to pay at registration, and whether the counter has taken it.
 *
 * SoftDeletes — the only table this phase adds that has them: a cancelled receipt is a
 * document that was issued and withdrawn, and the trail of what was asked for is the
 * point of keeping it.
 *
 * No BelongsToBranch (Phase 2 §2.2); the branch predicate is written by hand.
 */
class RegistrationReceipt extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code', 'branch_id', 'student_course_id',
        'total_amount_usd', 'required_now_usd', 'paid_amount_usd',
        'next_due_date', 'status', 'notes',
        'treasury_log_id', 'collected_by', 'collected_at',
    ];

    protected $casts = [
        'status' => RegistrationReceiptStatus::class,
        'total_amount_usd' => 'decimal:2',
        'required_now_usd' => 'decimal:2',
        'paid_amount_usd' => 'decimal:2',
        'next_due_date' => 'date',
        'collected_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The enrolment the receipt is against; the student is reached through it. */
    public function studentCourse(): BelongsTo
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }

    public function treasuryLog(): BelongsTo
    {
        return $this->belongsTo(MainTreasuryLog::class, 'treasury_log_id');
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'collected_by');
    }

    /**
     * Computed, never stored — the third-number rule (Phase 2 §3.5). A stored remainder
     * is a number that can disagree with the two it derives from.
     */
    public function getRemainingUsdAttribute(): float
    {
        return (float) $this->total_amount_usd - (float) $this->paid_amount_usd;
    }
}
