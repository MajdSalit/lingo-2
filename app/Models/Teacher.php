<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Teacher extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = [
        'employee_id',
        'branch_id'
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function lessonPlan()
    {
        return $this->hasMany(LessonPlan::class);
    }

    /**
     * A Teacher can teach Many Courses.
     */
    public function courses()
    {
        return $this->belongsToMany(Course::class, 'teacher_courses')
                    ->using(TeacherCourse::class)
                    ->withPivot('branch_id')
                    ->withTimestamps();
    }

    public function sessionPrices()
    {   
    return $this->hasMany(TeacherSessionPrice::class);
    }
}
