<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AboutUsSection extends Model
{
    use HasFactory;
    
    protected $fillable = ['section_name', 'section_header', 'section_description'];

    protected $casts = [
        // Tell Eloquent to cast this column to our specific Enum class
        'section_name' => AboutUsSection::class,
    ];
}
