<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use HasFactory, SoftDeletes,BelongsToBranch;

    protected $fillable = ['user_id', 'residence_area_id'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Where they live
    public function residenceArea()
    {
        // Because the column name doesn't follow the exact 'area_id' default, 
        // we must pass our custom foreign key as the second argument.
        return $this->belongsTo(Area::class, 'residence_area_id');
    }

public function courses()
    {
        return $this->belongsToMany(Course::class, 'student_course', 'student_id', 'course_id', 'branch_id')
                    // 👇 TELL ELOQUENT TO USE OUR NEW PIVOT MODEL
                    ->using(StudentCourse::class) 
                    ->withPivot('ended', 'paid', 'total_price','total_attended_sessions') 
                    ->withTimestamps();
    }

    public function notes(){
        return $this->hasMany(AdminStudentNote::class);
    }

    public function blacklist(){
        return $this->hasMany(StudentBlacklist::class);
    }
}
