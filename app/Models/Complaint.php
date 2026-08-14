<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Complaint extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    protected $table = 'complaints';

    protected $fillable = [
        'branch_id',
        'complainant_id',
        'accused_id',
        'title',
        'description',
        'attachment_file',
        'priority',
        'status',
        'resolution_notes',
        'resolved_by',
        'resolved_at',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
        'priority' => 'string', // Recommend mapping to a PriorityEnum
        'status' => 'string', // Recommend mapping to a StatusEnum
    ];

    /**
     * The user who submitted the complaint.
     */
    public function complainant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'complainant_id');
    }

    /**
     * The user being complained about.
     */
    public function accused(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accused_id');
    }

    /**
     * The admin/HR employee who closed the ticket.
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'resolved_by');
    }
}
