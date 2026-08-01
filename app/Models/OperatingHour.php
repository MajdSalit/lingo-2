<?php

namespace App\Models;

use App\Enums\DayOfWeek;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OperatingHour extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;
    
    protected $fillable = ['day', 'open_hour', 'close_hour', 'isClosed'];


    protected $casts = [
        'day' => DayOfWeek::class,
        'is_closed' => 'boolean',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
