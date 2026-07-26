<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MonthlyTeacherQuota extends Model
{
    use HasFactory;

    protected $fillable = [
        'teacher_id',
        'branch_id',
        'hours_sum',
        'done',
    ];

    //making hte teacher table
    public function employee(){
        return $this->belongsTo(Employee::class);
    }

    public function branch(){
        return $this->belongsTo(Branch::class);
    }
}
