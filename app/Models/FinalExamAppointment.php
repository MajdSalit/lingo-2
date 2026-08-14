<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinalExamAppointment extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'student_course_id',
        'branch_id',
        'secretary_id',
        'scheduled_at',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
    ];

    public function studentCourse(): BelongsTo
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }

    /**
     * The secretary who scheduled it. Nullable — the row outlives them.
     */
    public function secretary(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'secretary_id');
    }
}
