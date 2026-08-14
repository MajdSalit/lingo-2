<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasuryClosure extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'treasury_id', 'employee_id', 'closure_date',
        'expected_syp_new', 'actual_syp_new', 'discrepancy', 'notes', 'is_locked',
    ];

    protected $casts = [
        'closure_date' => 'date',
        'expected_syp_new' => 'decimal:2',
        'actual_syp_new' => 'decimal:2',
        'discrepancy' => 'decimal:2',
        'is_locked' => 'boolean',
    ];

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(MainTreasury::class, 'treasury_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
