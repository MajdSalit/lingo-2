<?php

namespace App\Models;

use App\Enums\AppearanceMode;
use App\Enums\Locale;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserPreference extends Model
{
    use HasFactory;

    // No branch_id — preferences belong to a user, who is institute-wide
    protected $fillable = [
        'user_id',
        'locale',
        'appearance',
    ];

    protected $casts = [
        'locale' => Locale::class,
        'appearance' => AppearanceMode::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
