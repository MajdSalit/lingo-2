<?php

namespace App\Models;

use App\Enums\PayrollApprovalStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The state of one branch's payroll month (spec §2.6).
 *
 * Not a payslip: teacher_payrolls and employee_payrolls keep their own per-person status
 * strings untouched. This row answers "was August approved here, and has the money
 * arrived?" — and, because of the unique key behind it, answers it exactly once.
 *
 * No BelongsToBranch (Phase 2 §2.2); the branch predicate is written by hand.
 */
class PayrollPeriod extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id', 'month', 'year', 'approval_status', 'rejection_reason',
        'requested_amount_syp_new', 'transferred_amount_syp_new',
        'submitted_by', 'approved_by', 'funds_confirmed_by',
        'submitted_at', 'approved_at',
        'funds_requested_at', 'funds_sent_at', 'funds_received_at',
    ];

    protected $casts = [
        'approval_status' => PayrollApprovalStatus::class,
        'month' => 'integer',
        'year' => 'integer',
        'requested_amount_syp_new' => 'decimal:2',
        'transferred_amount_syp_new' => 'decimal:2',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'funds_requested_at' => 'datetime',
        'funds_sent_at' => 'datetime',
        'funds_received_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The accountant who sent the month up for approval. */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'submitted_by');
    }

    /** The manager who approved or rejected it — a different person by design. */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approved_by');
    }

    public function fundsConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'funds_confirmed_by');
    }
}
