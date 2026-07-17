<?php
namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use HasFactory, SoftDeletes,BelongsToBranch;

    protected $fillable = ['user_id', 'branch_id', 'residence_area_id'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    
    // The branch they study at
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    // Where they live
    public function residenceArea()
    {
        // Because the column name doesn't follow the exact 'area_id' default, 
        // we must pass our custom foreign key as the second argument.
        return $this->belongsTo(Area::class, 'residence_area_id');
    }
}