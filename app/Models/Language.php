<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Language extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'levels_number',
        'courses_number',
    ];

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function levels()
    {
        // Eloquent treats 'courses' as a pivot table connecting languages to levels.
        // We chain ->distinct() so if you have 3 different "English A1" courses,
        // it only counts the "A1" level once for the total Levels count.
        return $this->belongsToMany(Level::class, 'courses', 'language_id', 'level_id')
            ->distinct();
    }

    public function placement()
    {
        return $this->hasMany(PlacementTest::class);
    }

    public function libraryFile()
    {
        return $this->hasMany(LibraryFile::class);
    }
}
