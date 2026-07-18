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

    

    // Users who have this as a secondary role
    public function users()
    {
        return $this->belongsToMany(User::class, 'role_user');
    }
}