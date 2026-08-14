<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Level extends Model
{
    use HasFactory;

    protected $fillable = ['name'];

    public function courses()
    {
        return $this->hasMany(Course::class);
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
