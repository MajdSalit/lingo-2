<?php

namespace App\Models;

use App\Enums\MultimediaType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlacementTestMediaURL extends Model
{
    use HasFactory;

    protected $fillable = [
        'placement_test_id',
        'media_type',
        'file_url',
    ];

    protected $casts = ['media_type' => MultimediaType::class];

    protected $table = 'placement_test_media_URLs';

    public function placement()
    {
        return $this->belongsTo(PlacementTest::class);
    }
}
