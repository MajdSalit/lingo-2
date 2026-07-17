<?php

namespace App\Traits;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Builder;

/**
 * @method static void addGlobalScope(string $identifier, \Closure $scope)
 * @method \Illuminate\Database\Eloquent\Relations\BelongsTo belongsTo(string $related, string $foreignKey = null, string $ownerKey = null, string $relation = null)
 * @mixin \Illuminate\Database\Eloquent\Model
 */
trait BelongsToBranch
{
    protected static function bootBelongsToBranch()
    {
        static::addGlobalScope('branch', function (Builder $builder) {
            
            if (auth()->check()) {
                /** @var \App\Models\User $user */
                $user = auth()->user();

                if ($user->employee) {
                    $builder->where('branch_id', $user->employee->branch_id);
                }
            }
        });
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}