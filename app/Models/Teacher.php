<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Teacher extends Model
{
    // NO BelongsToBranch: `teachers` has no branch_id column, so the global scope
    // emitted `where teachers.branch_id = ?` and failed at the database on every
    // authenticated query. Teacher scoping goes through teacher_courses.branch_id,
    // which is a real column and already carries the trait.
    use HasFactory, SoftDeletes;

    protected $fillable = ['employee_id'];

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

    public function workHourSchedules(): HasMany
    {
        return $this->hasMany(TeacherWorkHourSchedule::class, 'teacher_id');
    }

    public function payrolls(): HasMany
    {
        return $this->hasMany(TeacherPayroll::class, 'teacher_id');
    }

    /** The cohorts this instructor was booked to teach. */
    public function batches(): HasMany
    {
        return $this->hasMany(CourseBatch::class, 'teacher_id');
    }
}
