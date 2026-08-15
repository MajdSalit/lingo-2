<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LessonPlan extends Model
{
    use HasFactory;

    protected $fillable = [
        'teacher_id',
        'plan_date',
    ];

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function sessions()
    {
        return $this->hasMany(StudentSessionReservation::class);
    }

    /**
     * The timetable row that generated this plan, if it came from a cohort. Plans made
     * through the teacher-facing API have none.
     */
    public function batchSession(): HasOne
    {
        return $this->hasOne(CourseBatchSession::class);
    }
}
