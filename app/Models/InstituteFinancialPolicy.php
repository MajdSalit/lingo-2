<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per branch. The ABSENCE of a row means "no policy", which is read as ALLOW —
 * a branch nobody has configured must not silently stop taking bookings.
 */
class InstituteFinancialPolicy extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'block_unpaid_reservations', 'unpaid_session_allowance',
    ];

    protected $casts = [
        'block_unpaid_reservations' => 'boolean',
        'unpaid_session_allowance' => 'integer',
    ];
}
