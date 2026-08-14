<?php

namespace App\Models;

use App\Enums\ReportType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class InstituteStatisticsReport extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'generator_id',
        'pdf',
        'type',
    ];

    protected $casts = [
        // Cast the database string back into our strict PHP Enum object
        'type' => ReportType::class,
    ];

    /**
     * Relationship: Which branch does this report belong to?
     */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Relationship: The user (admin) who generated the report.
     */
    public function generator()
    {
        return $this->belongsTo(Employee::class, 'generator_id');
    }
}
