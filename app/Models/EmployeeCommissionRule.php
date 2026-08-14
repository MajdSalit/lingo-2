<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class EmployeeCommissionRule extends Pivot
{
    protected $table = 'employee_commission_rule';

    protected $fillable = [
        'employee_id',
        'commission_rule_id',
        'override_value',
    ];

    protected $casts = [
        'override_value' => 'decimal:2',
    ];
}
