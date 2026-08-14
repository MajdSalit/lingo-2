<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use BelongsToBranch, HasFactory, SoftDeletes;

    protected $fillable = ['user_id', 'job_title', 'branch_id'];

    public function teacher()
    {
        return $this->hasOne(Teacher::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function monthlyTeacherQuotas()
    {
        return $this->hasMany(MonthlyTeacherQuota::class);
    }

    public function adminStudentNote()
    {
        return $this->hasMany(AdminStudentNote::class);
    }

    public function blacklist()
    {
        return $this->hasMany(StudentBlacklist::class);
    }

    public function commissionRules(): BelongsToMany
    {
        return $this->belongsToMany(
            CommissionRule::class,
            'employee_commission_rule',
            'employee_id',
            'commission_rule_id'
        )
            ->using(EmployeeCommissionRule::class)
            ->withPivot('override_value')
            ->withTimestamps();
    }

    /**
     * The financial ledgers (commissions/bonuses) earned by this employee.
     */
    public function ledgers(): HasMany
    {
        return $this->hasMany(EmployeeLedger::class, 'employee_id');
    }

    /**
     * The monthly payrolls generated for this employee.
     */
    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class, 'employee_id');
    }

    /**
     * The treasuries (safes) where this employee is the designated custodian.
     */
    public function assignedTreasuries(): HasMany
    {
        return $this->hasMany(MainTreasury::class, 'employee_id');
    }

    /**
     * The treasury transaction logs executed by this employee.
     */
    public function executedTreasuryLogs(): HasMany
    {
        return $this->hasMany(MainTreasuryLog::class, 'employee_id');
    }

    /**
     * The complaints this employee has resolved.
     */
    public function resolvedComplaints(): HasMany
    {
        return $this->hasMany(Complaint::class, 'resolved_by');
    }
}
