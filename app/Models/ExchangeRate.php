<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * No BelongsToBranch: the institute runs one rate, not one per branch.
 * The newest row is the current rate; the older rows are the history.
 */
class ExchangeRate extends Model
{
    use HasFactory;

    protected $fillable = ['syp_new_rate', 'notes', 'updated_by'];

    protected $casts = ['syp_new_rate' => 'decimal:2'];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'updated_by');
    }
}
