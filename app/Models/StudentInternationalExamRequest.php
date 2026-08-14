<?php

namespace App\Models;

use App\Enums\InternationalExamRequestStatus;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentInternationalExamRequest extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'student_id',
        'course_id',
        'branch_id',
        'price',
        'status',
        'notes',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'status' => InternationalExamRequestStatus::class,
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
