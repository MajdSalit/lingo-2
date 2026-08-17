<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeLedger extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'employee_ledgers';

    protected $fillable = [
        'employee_id',
        'branch_id',
        'amount',
        'bonus_date',
        'description',
        'created_by',
        'source_type',
        'source_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'bonus_date' => 'date',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The employee who granted a hand-granted bonus. Null on auto-earned rows. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
