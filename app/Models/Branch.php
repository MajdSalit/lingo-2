<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['name', 'area_id', 'phone', 'is_active'];

    // The physical location of the branch
    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    // A branch has many registered students
    public function students()
    {
        return $this->hasMany(Student::class);
    }
}