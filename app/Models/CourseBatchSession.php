<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dated slot of a cohort's timetable.
 *
 * No SoftDeletes: the row is part of the schedule its batch owns, and the batch is what
 * soft-deletes. A session that should not happen is a cancelled batch, not a hidden row
 * inside a live one.
 */
class CourseBatchSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'course_batch_id', 'lesson_plan_id', 'sequence', 'session_date',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'session_date' => 'date',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CourseBatch::class, 'course_batch_id');
    }

    /**
     * The instructor's plan for that date. student_session_reservations books against a
     * lesson plan, so this link is what keeps the existing reservation machinery working
     * over a cohort it knows nothing about.
     */
    public function lessonPlan(): BelongsTo
    {
        return $this->belongsTo(LessonPlan::class);
    }
}
