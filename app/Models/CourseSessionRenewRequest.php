<?php

namespace App\Models;

use App\Enums\SessionRenewRequestStatus;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseSessionRenewRequest extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'student_course_id',
        'branch_id',
        'renewal_sessions_count',
        'price',
        'status',
    ];

    protected $casts = [
        'renewal_sessions_count' => 'integer',
        'price' => 'decimal:2',
        'status' => SessionRenewRequestStatus::class,
    ];

    public function studentCourse(): BelongsTo
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }
}
