<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CommissionRule extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'commission_rules';

    protected $fillable = [
        'name',
        'trigger_action',
        'calculation_type',
        'default_value',
    ];

    protected $casts = [
        'calculation_type' => 'string',
        'default_value' => 'decimal:2',
    ];

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_commission_rule')
            ->using(EmployeeCommissionRule::class)
            ->withPivot('override_value')
            ->withTimestamps();
    }
}
