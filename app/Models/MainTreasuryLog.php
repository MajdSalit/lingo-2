<?php

namespace App\Models;

use App\Enums\TreasuryLogType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
        'paid_usd',
        'paid_syp_new',
        'rate_used',
        'category',
        'title',
        'reversal_of_id',
    ];

    protected $casts = [
        // The previous array declared 'transaction_type' twice — the second entry
        // ('string') silently won, so the enum cast never ran.
        'transaction_type' => TreasuryLogType::class,
        'amount' => 'decimal:2',
        'paid_usd' => 'decimal:2',
        'paid_syp_new' => 'decimal:2',
        'rate_used' => 'decimal:2',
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

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function banknoteSerials(): HasMany
    {
        return $this->hasMany(UsdBanknoteSerial::class, 'treasury_log_id');
    }
}
