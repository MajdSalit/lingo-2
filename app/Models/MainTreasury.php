<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MainTreasury extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    protected $table = 'main_treasuries';

    protected $fillable = [
        'branch_id',
        'employee_id',
        'name',
        'balance',
        'is_active',
    ];

    protected $casts = [
        'balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(MainTreasuryLog::class, 'treasury_id');
    }
}
