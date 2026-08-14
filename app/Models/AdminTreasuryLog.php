<?php

namespace App\Models;

use App\Enums\TreasuryLogType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AdminTreasuryLog extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'admin_treasury_id', 'employee_id',
        'transaction_type', 'amount', 'description', 'source_type', 'source_id',
    ];

    protected $casts = [
        'transaction_type' => TreasuryLogType::class,
        'amount' => 'decimal:2',
    ];

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(AdminTreasury::class, 'admin_treasury_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
