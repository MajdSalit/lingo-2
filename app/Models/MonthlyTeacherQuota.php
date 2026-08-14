<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MonthlyTeacherQuota extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'teacher_id',
        'branch_id',
        'start_date',
        'hours_sum',
        'done',
    ];

    // making hte teacher table
    public function employee()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
