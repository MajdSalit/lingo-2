<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AdminStudentNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'admin_id',
        'student_id',
        'description',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'admin_id');
    }
}
