<?php

namespace App\Models;

use App\Enums\TreasuryLogType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class MainTreasuryLog extends Model
{
    use BelongsToBranch, HasFactory;

    protected $table = 'main_treasury_logs';

    protected $fillable = [
        'branch_id',
        'treasury_id',
        'employee_id',
        'transaction_type',
        'amount',
        'description',
        'source_type',
        'source_id',
    ];

    protected $casts = [
        'transaction_type' => TreasuryLogType::class,
        'amount' => 'decimal:2',
        'transaction_type' => 'string',
    ];

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(MainTreasury::class, 'treasury_id');
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
