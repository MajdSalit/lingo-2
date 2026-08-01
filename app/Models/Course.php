<?php

namespace App\Models;

use App\Enums\CourseLevel;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Course extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = ['level', 'language', 'price', 'duration', 'session_count', 'contract', 'price_in_new_syp','branch_id'];

    protected $casts = ['level' => CourseLevel::class];

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function level()
    {
        return $this->belongsTo(Level::class);
    }
    public function students() {
        return $this->belongsToMany(Student::class, 'student_course', 'course_id', 'student_id')
                ->using(StudentCourse::class)
                ->withPivot('ended', 'paid', 'total_price', 'total_attended_sessions')
                ->withTimestamps();
    }

    /**
     * A Course can be taught by Many Teachers.
     */
    public function teachers()
    {
        // 1. Point to the Teacher model
        // 2. Specify your custom table name ('teacher_courses')
        return $this->belongsToMany(Teacher::class, 'teacher_courses')
                    ->using(TeacherCourse::class) // Tell Laravel to use your custom Pivot model!
                    ->withPivot('branch_id')      // Automatically fetch the branch_id when queried
                    ->withTimestamps();           // Automatically update created_at/updated_at on the pivot
    }   
}
