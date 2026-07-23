<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Session extends Model
{
    use HasFactory;
    protected $fillable = [

        'teacher_id',
        'lesson_plan_id',
        'student_course_id',
        'session_date',
        'dual_session',
        'is_fixed',
        'session_type',
        'attended',
        'session_content'
    ];


    public function lessonPlan()
    {
        return $this->belongsTo(LessonPlan::class);
    }
}
