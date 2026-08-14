<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes; // Added SoftDeletes

    protected $fillable = [
        'first_name', 'middle_name', 'last_name',
        'email', 'phone_number', 'password',
        'is_active', 'profile_image',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
    ];

    /**
     * `users` has no name column — only first/middle/last. PayrollService and the
     * payroll blade both read `->name` and get null. Everything new uses this.
     */
    public function getFullNameAttribute(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name, $this->middle_name, $this->last_name,
        ])));
    }

    public function preference()
    {
        return $this->hasOne(UserPreference::class);
    }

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
