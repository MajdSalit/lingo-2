<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeacherSessionPrice extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'teacher_id',
        'plural_session_price',
        'dual_session_price',
    ];

    protected $casts = [
        // Cast MySQL strings into precise PHP floats for API consistency
        'plural_session_price' => 'decimal:2',
        'dual_session_price'   => 'decimal:2',
    ];

    /**
     * Relationship: Which branch does this price tier belong to?
     */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Relationship: The teacher this pricing applies to.
     */
    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }
}