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

                // 1. Defensively check if the relation is in RAM
                if (! $user->relationLoaded('employee')) {
                    
                    // 2. Query strictly using the method (), bypassing magic properties
                    $employeeProfile = $user->employee()->withoutGlobalScopes()->first();
                    
                    // 3. Cache it in the model's relation array
                    $user->setRelation('employee', $employeeProfile);
                }

                // 4. Safely read from the relation array strictly (NO magic $user->employee call)
                $employee = $user->getRelationValue('employee');

                // 5. Apply the scope
                if ($employee) {
                    $builder->where('branch_id', $employee->branch_id);
                }
            }
        });
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}