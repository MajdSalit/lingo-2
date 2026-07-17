<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    use HasFactory;

    protected $fillable = ['name','is_core'];

    public function permissions()
    {
        return $this->belongsToMany(Permission::class)->withPivot('is_core_permission')->withTimestamps();
    }

    // Add this to app/Models/Role.php
    
    // Users who have this as their primary role
    public function primaryUsers()
    {
        return $this->hasMany(User::class, 'role_id');
    }

    // Users who have this as a secondary role
    public function secondaryUsers()
    {
        return $this->belongsToMany(User::class, 'role_user');
    }
}