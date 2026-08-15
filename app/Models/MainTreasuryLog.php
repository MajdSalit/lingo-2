<?php

namespace App\Models;

use App\Enums\TreasuryLogType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
        'tender_parent_id',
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

    /** The first voucher of the tender this one is a later leg of. */
    public function tenderParent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'tender_parent_id');
    }

    /** The later legs of the tender this voucher opened. */
    public function tenderLegs(): HasMany
    {
        return $this->hasMany(self::class, 'tender_parent_id');
    }

    /**
     * Every voucher written by the same tender, this one included, oldest first.
     *
     * A payment settling both a fine and the course fee writes one voucher per part,
     * because each part belongs to a different treasury category. The parts are only
     * identifiable as one tender through tender_parent_id: they agree on branch,
     * treasury, employee, source_type, source_id and all but the milliseconds of
     * created_at — and so does every other payment the same enrolment ever makes, so
     * pairing by timestamp or by source_id mis-pairs the moment a student pays twice.
     *
     * Either leg may be presented, so the group is assembled from the parent down
     * whichever end is asked for.
     */
    public function tenderGroup(): Collection
    {
        $parentId = $this->tender_parent_id ?? $this->id;

        return static::where(fn (Builder $query) => $query
            ->where('id', $parentId)
            ->orWhere('tender_parent_id', $parentId))
            ->orderBy('id')
            ->get();
    }

    /** The OTHER legs of this voucher's tender; empty when it stands alone. */
    public function relatedTenderIds(): array
    {
        return $this->tenderGroup()
            ->reject(fn (self $leg) => (int) $leg->id === (int) $this->id)
            ->map(fn (self $leg) => (int) $leg->id)
            ->values()
            ->all();
    }

    public function banknoteSerials(): HasMany
    {
        return $this->hasMany(UsdBanknoteSerial::class, 'treasury_log_id');
    }
}
