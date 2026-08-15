<?php

namespace App\Models;

use App\Enums\BackupStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record of one backup attempt — institute-wide, because a database dump is not
 * per-branch.
 *
 * No SoftDeletes: a hidden attempt is an attempt the log cannot account for, and the
 * failures are half the value of the table.
 */
class DatabaseBackup extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'file_name', 'file_path', 'disk', 'file_size_bytes',
        'status', 'error', 'table_count', 'row_count', 'created_by',
    ];

    protected $casts = [
        'status' => BackupStatus::class,
        'file_size_bytes' => 'integer',
        'table_count' => 'integer',
        'row_count' => 'integer',
    ];

    /** Null = the scheduler, which does not exist yet. */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
