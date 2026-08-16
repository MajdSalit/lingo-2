<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A fine levied against an enrolment, held as its own receivable.
 *
 * NOT to be confused with `reservation_fines`, which is session-specific and belongs to
 * a different feature entirely.
 */
class StudentFine extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    protected $fillable = [
        'branch_id', 'student_course_id', 'treasury_log_id',
        'amount', 'paid_amount', 'reason', 'issued_by', 'paid_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function studentCourse(): BelongsTo
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }

    /** The zero-cash voucher that recorded the levy. */
    public function treasuryLog(): BelongsTo
    {
        return $this->belongsTo(MainTreasuryLog::class, 'treasury_log_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'issued_by');
    }

    /** What is still owed on this fine. Zero once it is settled. */
    public function getOutstandingAttribute(): float
    {
        return (float) $this->amount - (float) $this->paid_amount;
    }
}
