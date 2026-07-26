<?php

namespace App\Models;

use App\Enums\CourseLevel;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Course extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    protected $fillable = ['level', 'language', 'price', 'duration', 'session_count', 'contract', 'price_in_new_syp'];

    protected $casts = ['level' => CourseLevel::class];

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function level()
    {
        return $this->belongsTo(Level::class);
    }
    
    public function students()
    {
        return $this->belongsToMany(Student::class, 'student_course', 'course_id', 'student_id');
    }
}
