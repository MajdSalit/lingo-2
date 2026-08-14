<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeePayroll extends Model
{
    // Added the Multi-Tenancy Trait
    use BelongsToBranch, HasFactory;

    protected $table = 'employee_payrolls';

    protected $fillable = [
        'branch_id',
        'employee_id',
        'month',
        'year',
        'base_salary',
        'total_commissions',
        'total_deductions',
        'net_pay',
        'status',
        'pdf_file_path',
    ];

    protected $casts = [
        'month' => 'integer',
        'year' => 'integer',
        'base_salary' => 'decimal:2',
        'total_commissions' => 'decimal:2',
        'total_deductions' => 'decimal:2',
        'net_pay' => 'decimal:2',
        'status' => 'string',
    ];

    /**
     * The employee receiving this payroll.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
