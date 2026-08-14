<?php

namespace App\Models;

use App\Enums\LibraryFileType;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LibraryFile extends Model
{
    // library_files.branch_id is a real column, so the model carries the scope. Reads
    // that must span branches (or run with no authenticated user) call
    // withoutGlobalScopes() explicitly.
    use BelongsToBranch, HasFactory, SoftDeletes;

    // directory_id was missing, so mass-assignment silently dropped it and every insert
    // failed on the NOT NULL foreign key.
    protected $fillable = ['file_name', 'file_type', 'size_bytes', 'branch_id', 'language_id', 'level_id', 'course_id', 'directory_id', 'path'];

    protected $casts = ['file_type' => LibraryFileType::class, 'size_bytes' => 'integer'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function level()
    {
        return $this->belongsTo(Level::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }
}
