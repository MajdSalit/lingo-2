<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StudentSessionReservation extends Model
{
    use HasFactory;

    // Mirrors 2026_07_25_003619_create_student_session_reservations_table. The previous
    // list named 'teacher_id', which is not a column — the teacher comes via lesson_plan.
    protected $fillable = [
        'lesson_plan_id',
        'student_course_id',
        'session_date',
        'dual_session',
        'is_fixed',
        'session_type',
        'attended',
        'session_content',
    ];

    protected $casts = [
        'attended' => AttendanceStatus::class,
        'session_type' => SessionType::class,
        'session_date' => 'datetime',
        'dual_session' => 'boolean',
        'is_fixed' => 'boolean',
    ];

    public function lessonPlan()
    {
        return $this->belongsTo(LessonPlan::class);
    }

    public function studentCourse()
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }

    public function summary()
    {
        return $this->hasOne(StudentSessionSummary::class, 'student_session_reservation_id');
    }

    public function reservationFine()
    {
        return $this->hasOne(ReservationFine::class);
    }
}
