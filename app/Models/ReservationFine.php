<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReservationFine extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'reservation_id',
        'student_course_id',
        'fine_amount',
        'paid',
    ];

    protected $casts = [
        'fine_amount' => 'decimal:2',
        'paid' => 'boolean',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * CORRECTED: BelongsTo because this table holds 'reservation_id'
     */
    public function sessionReservation()
    {
        return $this->belongsTo(StudentSessionReservation::class, 'reservation_id');
    }

    /**
     * THE NEW RELATIONSHIP: Linking directly to the upgraded Pivot Model
     */
    public function studentCourse()
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }
}
