<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InstituteDetailsToBranches extends Model
{
    use HasFactory;

    protected $fillable = [
        'email',
        'landline_number',
        'address',
        'description',
    ];

    protected $table = 'institute_details_to_branches';
}
