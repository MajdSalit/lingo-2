<?php

namespace App\Models;

use App\Enums\ManagerAppointmentStatus;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManagerAppointment extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'secretary_id',
        'branch_id',
        'appointment_date',
        'appointment_hour',
        'appointer_name',
        'description',
        'status',
    ];

    protected $casts = [
        'appointment_date' => 'date',
        'status' => ManagerAppointmentStatus::class,
    ];

    /**
     * The secretary who booked the appointment. Nullable — the row outlives them.
     */
    public function secretary(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'secretary_id');
    }
}
