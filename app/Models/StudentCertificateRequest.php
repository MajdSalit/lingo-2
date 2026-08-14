<?php

namespace App\Models;

use App\Enums\CertificateRequestStatus;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentCertificateRequest extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'student_course_id',
        'branch_id',
        'price',
        'status',
        'paid_at',
        'delivered_at',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'status' => CertificateRequestStatus::class,
        'paid_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function studentCourse(): BelongsTo
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }
}
