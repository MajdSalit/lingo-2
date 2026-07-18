<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Governorate extends Model
{
    use HasFactory;

    protected $fillable = ['name'];

    // A governorate has many students, THROUGH its areas
    public function students()
    {
        return $this->hasManyThrough(Student::class, Area::class);
    }

    public function areas()
    {
        return $this->hasMany(Area::class);
    }
}
