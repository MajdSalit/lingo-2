<?php

namespace App\Models;

use App\Enums\TreasuryLogType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MainTreasuryLog extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'amount',
        'amount_foreign_currency',
        'type',
        'description',
        'balance',
    ];

    protected $casts = [
        // Cast the database string back into our strict PHP Enum object
        'type' => TreasuryLogType::class,
        
        // Cast financial strings from MySQL into precise PHP decimals (floats)
        'amount' => 'decimal:2',
        'amount_foreign_currency' => 'decimal:2',
        'balance' => 'decimal:2',
    ];

    /**
     * Relationship: Which branch does this treasury log belong to?
     */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}