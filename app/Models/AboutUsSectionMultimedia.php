<?php

namespace App\Models;

use App\Enums\MultimediaType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AboutUsSectionMultimedia extends Model
{
    use HasFactory, SoftDeletes;

    // FIX: Explicitly define the table name because 'multimedia' doesn't pluralize normally
    protected $table = 'about_us_section_multimedia';

    protected $fillable = [
        'section_id',
        'type',
        'file_url',
    ];

    protected $casts = [
        // Automatically cast the database string back to our strict PHP Enum
        'type' => MultimediaType::class,
    ];

    /**
     * Relationship: The UI section this multimedia belongs to.
     */
    public function section()
    {
        return $this->belongsTo(AboutUsSection::class, 'section_id');
    }
}
