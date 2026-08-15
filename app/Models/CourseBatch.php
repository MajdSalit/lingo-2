<?php

namespace App\Models;

use App\Enums\BatchStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One cohort: a course, an instructor, a weekly rhythm and a generated timetable.
 *
 * No BelongsToBranch, following Phase 2 §2.2: the trait reads the branch off the
 * authenticated caller and is inert whenever there is none, which is how Phase 1 hid real
 * bugs. These endpoints are handed their branch explicitly and write the predicate by
 * hand.
 */
class CourseBatch extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The contract's day codes against Carbon's `dayOfWeek`, where 0 is Sunday.
     *
     * Here, on the model, rather than in the service or the seeder, because both generate
     * a timetable from the same `schedule_days` column and a private copy in each is
     * exactly how two generators start disagreeing about which day 'THU' is. Same reason
     * InventoryItem::resolve() lives on its model.
     *
     * NOT App\Enums\DayOfWeek: that enum holds 'Monday'-style names, and validating the
     * contract's 'SUN'/'TUE'/'THU' against it would reject every legal payload.
     */
    public const DAY_NUMBERS = [
        'SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6,
    ];

    protected $fillable = [
        'code', 'course_id', 'branch_id', 'teacher_id', 'instructor_name',
        'start_date', 'schedule_days', 'total_sessions', 'max_capacity',
        'status', 'created_by',
    ];

    protected $casts = [
        'status' => BatchStatus::class,
        'start_date' => 'date',
        'schedule_days' => 'array',
        'total_sessions' => 'integer',
        'max_capacity' => 'integer',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Who teaches the cohort. instructor_name is the frozen copy of what was typed. */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    /** The employee who opened the cohort — not the instructor who teaches it. */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /** The generated timetable, always in teaching order rather than insert order. */
    public function sessions(): HasMany
    {
        return $this->hasMany(CourseBatchSession::class)->orderBy('sequence');
    }
}
