<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Course extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    // Mirrors 2026_07_15_000014_create_courses_table exactly. The previous list named
    // 'level', 'language' and 'price', none of which are columns.
    protected $fillable = [
        'course_name', 'branch_id', 'language_id', 'level_id', 'description',
        'price_in_dollar', 'price_in_new_syp', 'duration', 'session_count', 'contract',
    ];

    // No cast for 'level': the column is level_id, a foreign key to `levels`.

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function level()
    {
        return $this->belongsTo(Level::class);
    }

    public function students()
    {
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

    public function placement()
    {
        return $this->hasMany(PlacementTest::class);
    }

    public function libraryFile()
    {
        return $this->hasMany(LibraryFile::class);
    }

    public function quizQuestions(): HasMany
    {
        return $this->hasMany(QuizQuestion::class);
    }

    public function sessionRenewRequests(): HasMany
    {
        return $this->hasMany(CourseSessionRenewRequest::class);
    }

    /** The cohorts running this course. Occupancy is reported per course, not per batch. */
    public function batches(): HasMany
    {
        return $this->hasMany(CourseBatch::class);
    }
}
