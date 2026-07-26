<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;

class TeacherCourse extends Pivot
{
    use HasFactory,BelongsToBranch;

    // protected $fillable = [
    //     'teacher_id',
    //     'course_id',
    //     'branch_id',
    // ];

    // 1. Explicitly define the table name because 'teacher_courses' 
    // breaks Laravel's default alphabetical naming rule ('course_teacher')
    protected $table = 'teacher_courses';

    // 2. A single row in this table belongs to one specific teacher
    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    // 3. A single row in this table belongs to one specific course
    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    // 4. A single row in this table belongs to one specific branch
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
