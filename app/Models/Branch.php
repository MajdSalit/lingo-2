<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'area_id', 'phone', 'is_active',
        'email', 'landline_number', 'address', 'description',
        'require_100_dollar_serial', 'is_main_warehouse',
    ];

    protected $casts = [
        'require_100_dollar_serial' => 'boolean',
        // Exactly one branch is the main warehouse. Read through the cast — there is no
        // isMainWarehouse() helper, deliberately, so there is one way to ask.
        'is_main_warehouse' => 'boolean',
    ];

    // The physical location of the branch
    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    public function lessonplan()
    {
        return $this->hasMany(LessonPlan::class);
    }

    public function MonthlyTeaacherQuota()
    {
        return $this->hasMany(MonthlyTeacherQuota::class);
    }

    public function operatingHours()
    {
        return $this->hasMany(OperatingHour::class);
    }

    public function placement()
    {
        return $this->hasMany(PlacementTest::class);
    }

    public function libraryFile()
    {
        return $this->hasMany(LibraryFile::class);
    }

    public function libraryDirectory()
    {
        return $this->hasMany(libraryDirectory::class);
    }

    public function treasuries(): HasMany
    {
        return $this->hasMany(MainTreasury::class, 'branch_id');
    }

    /**
     * All treasury transactions that occurred within this branch.
     */
    public function treasuryLogs(): HasMany
    {
        return $this->hasMany(MainTreasuryLog::class, 'branch_id');
    }

    public function teacherPayrolls(): HasMany
    {
        return $this->hasMany(TeacherPayroll::class, 'branch_id');
    }

    /** What this location physically holds. */
    public function inventoryStocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class, 'branch_id');
    }
}
