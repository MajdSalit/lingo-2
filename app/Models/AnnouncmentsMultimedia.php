<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AnnouncmentsMultimedia extends Model
{
    protected $fillable = ['announcment_id', 'media_url', 'media_type', 'branch_id'];

    public function announcment()
    {
        return $this->belongsTo(Announcement::class, 'announcment_id');
    }

    use HasFactory;
}
