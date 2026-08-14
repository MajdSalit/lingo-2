<?php

namespace App\Models;

use App\Enums\PlacementTestStatus;
use App\Interfaces\FileStorageServiceInterface;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PlacementTest extends Model
{
    use BelongsToBranch, HasFactory,SoftDeletes;

    protected $fillable = [
        'test_name', 'branch_id', 'language_id', 'level_id', 'course_id', 'question_count',
        'duration_minutes', 'status', 'test_file', 'answer_file', 'media_file',
    ];

    protected $casts = ['status' => PlacementTestStatus::class];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function level()
    {
        return $this->belongsTo(Level::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    protected static function booted(): void
    {
        // Files survive a soft delete (so a restore still works) and are only
        // reclaimed once the row is permanently gone.
        static::forceDeleted(function (PlacementTest $test) {
            $storage = app(FileStorageServiceInterface::class);

            foreach ([$test->test_file, $test->answer_file, $test->media_file] as $url) {
                if ($url) {
                    $storage->delete($url);
                }
            }
        });
    }

    public function mediaUrl()
    {
        return $this->hasMany(PlacementTestMediaURL::class);
    }
}
