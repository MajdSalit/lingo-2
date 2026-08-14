<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * No BelongsToBranch: `usd_banknote_serials` has no branch_id. It reaches its branch
 * through treasury_log, which is scoped, so filtering happens there.
 */
class UsdBanknoteSerial extends Model
{
    use HasFactory;

    protected $fillable = ['treasury_log_id', 'student_id', 'serial_number', 'denomination'];

    protected $casts = ['denomination' => 'decimal:2'];

    public function treasuryLog(): BelongsTo
    {
        return $this->belongsTo(MainTreasuryLog::class, 'treasury_log_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
