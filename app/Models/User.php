<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes; // Added SoftDeletes

    protected $fillable = [
        'role_id', 'email', 'firstname', 'lastname', 
        'username','middle_name', 'phone_number', 'password', 'is_active', 
        'profile_image'
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
    ];

    

    // Many-to-Many: Additional roles via the role_user pivot table
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    // A User might have an Employee profile
    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    // A User might have a Student profile
    public function student()
    {
        return $this->hasOne(Student::class);
    }
}