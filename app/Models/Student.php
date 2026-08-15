<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// No BelongsToBranch: `students` has no branch_id column. A student's branch is derived
// from their latest student_course row — see App\Traits\ResolvesStudentContext.
class Student extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['user_id', 'student_code', 'residence_area_id'];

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
            ->withPivot('ended', 'paid', 'total_price', 'total_attended_sessions')
            ->withTimestamps();
    }

    /** The enrolment rows themselves — the only place a student's branch is recorded. */
    public function studentCourses()
    {
        return $this->hasMany(StudentCourse::class, 'student_id');
    }

    public function alerts()
    {
        return $this->hasMany(StudentAlert::class);
    }

    public function certificateRequests()
    {
        return $this->hasManyThrough(
            StudentCertificateRequest::class,
            StudentCourse::class,
            'student_id',
            'student_course_id',
            'id',
            'id'
        );
    }

    public function internationalExamRequests()
    {
        return $this->hasMany(StudentInternationalExamRequest::class);
    }

    public function notes()
    {
        return $this->hasMany(AdminStudentNote::class);
    }

    public function blacklist()
    {
        return $this->hasMany(StudentBlacklist::class);
    }

    /** Books, certificates and workbooks collected — the returnable ones are loans. */
    public function deliverables()
    {
        return $this->hasMany(StudentDeliverable::class);
    }
}
