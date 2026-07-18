<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Area extends Model
{
    use HasFactory;

    protected $fillable = ['governorate_id', 'name'];

    public function governorate()
    {
        return $this->belongsTo(Governorate::class);
    }

    public function branch()
    {
        return $this->hasMany(Branch::class);
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }
}
