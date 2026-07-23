<?php

namespace App\Traits;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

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

                // 1. Break the infinite loop and prevent N+1 DB queries.
                // Check if we have already loaded the employee into this request's memory.
                if (! $user->relationLoaded('employee')) {
                    
                    // 2. Fetch the employee, but explicitly disable global scopes 
                    // on this specific query so it doesn't trigger itself again!
                    $employee = $user->employee()->withoutGlobalScopes()->first();
                    
                    // 3. Cache the result directly into the User object's RAM.
                    $user->setRelation('employee', $employee);
                }

                // 4. Safely read from RAM (no database queries, no magic methods)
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