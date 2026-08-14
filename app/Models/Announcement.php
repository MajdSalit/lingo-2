<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    // branch_id is NULLABLE here: a null row is an institute-wide announcement, and the
    // trait's `where branch_id = X` excludes NULL. Reads that need the global rows must
    // call withoutGlobalScopes() and filter by hand.
    protected $fillable = [
        'branch_id',
        'admin_id',
        'title',
        'description',
        'action_payload',
    ];

    protected $casts = [
        // Automatically cast the JSON column to a PHP array
        'action_payload' => 'array',
    ];

    /**
     * Relationship: The branch this announcement belongs to (if not global)
     */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Relationship: The admin user who created the announcement
     */
    public function admin()
    {
        return $this->belongsTo(Employee::class, 'admin_id');
    }

    public function multimedia()
    {
        return $this->hasMany(AnnouncmentsMultimedia::class, 'announcment_id');
    }
}
