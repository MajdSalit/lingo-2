<?php

namespace App\Models;

use App\Enums\DayOfWeek;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TeacherWorkHourSchedule extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'teacher_id',
        'day',
        'start_hour',
        'end_hour',
    ];

    protected $casts = [
        // Automatically cast the database string back to our strict PHP Enum
        'day' => DayOfWeek::class,
    ];

    /**
     * Relationship: Which branch does this schedule block belong to?
     */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Relationship: The teacher this schedule belongs to.
     */
    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }
}
