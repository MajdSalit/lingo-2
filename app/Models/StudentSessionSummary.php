<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentSessionSummary extends Model
{
    use BelongsToBranch, HasFactory;

    protected $table = 'student_session_summaries';

    protected $fillable = [
        'student_session_reservation_id',
        'branch_id',
        'summary',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(StudentSessionReservation::class, 'student_session_reservation_id');
    }
}
