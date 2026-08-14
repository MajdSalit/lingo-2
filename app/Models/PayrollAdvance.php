<?php

namespace App\Models;

use App\Enums\PayrollAdvanceStatus;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollAdvance extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'employee_id', 'teacher_id', 'amount', 'reason',
        'status', 'requested_by', 'actioned_by', 'actioned_at',
    ];

    protected $casts = [
        'status' => PayrollAdvanceStatus::class,
        'amount' => 'decimal:2',
        'actioned_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by');
    }
}
