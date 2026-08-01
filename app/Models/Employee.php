<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = ['user_id', 'job_title','branch_id'];

    public function teacher()
    {
        return $this->hasOne(Teacher::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

        public function monthlyTeacherQuotas()
    {
        return $this->hasMany(MonthlyTeacherQuota::class);
    }

    public function adminStudentNote(){
        return $this->hasMany(AdminStudentNote::class);
    }

        public function blacklist(){
        return $this->hasMany(StudentBlacklist::class);
    }
}
