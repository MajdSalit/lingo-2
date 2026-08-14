<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherPayroll extends Model
{
    use BelongsToBranch, HasFactory;

    protected $table = 'teacher_payrolls';

    protected $fillable = [
        'branch_id',
        'teacher_id',
        'month',
        'year',
        'start_date',
        'end_date',
        'total_singular_sessions',
        'total_plural_sessions',
        'gross_salary',
        'previous_month_remainder',
        'bonus',
        'advance_amount',
        'deductions',
        'net_salary',
        'status',
        'pdf_file_path',
    ];

    protected $casts = [
        'month' => 'integer',
        'year' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'total_singular_sessions' => 'integer',
        'total_plural_sessions' => 'integer',

        // Strict financial precision
        'gross_salary' => 'decimal:2',
        'previous_month_remainder' => 'decimal:2',
        'bonus' => 'decimal:2',
        'advance_amount' => 'decimal:2',
        'deductions' => 'decimal:2',
        'net_salary' => 'decimal:2',

        'status' => 'string',
    ];

    /**
     * The teacher who owns this payroll record.
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'teacher_id');
    }
}
