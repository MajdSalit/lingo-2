<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class StudentCourse extends Pivot
{
    protected $table = 'student_course';

    //Enable auto-incrementing ID if your migration has $table->id()
    public $incrementing = true;

    protected $casts = [
        'paid' => 'float',
        'total_price' => 'float',
        'ended' => 'boolean',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function fines()
    {
        return $this->hasMany(ReservationFine::class, 'student_course_id');
    }
}
