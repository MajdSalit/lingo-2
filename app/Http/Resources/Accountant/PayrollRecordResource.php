<?php

namespace App\Http\Resources\Accountant;

use App\Models\EmployeePayroll;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One payslip, from either table, under one key set (spec §2.7).
 *
 * The two tables are NOT symmetric and that is the point of this class: base pay is
 * `base_salary` on a staff row and `gross_salary` on a teacher's, additions are
 * `total_commissions` against `bonus`, and the net is `net_pay` against `net_salary`. A
 * caller who edited `EMP-3` and `TCH-3` should not have to read two different shapes back,
 * so the columns are read per table and reported under one name.
 *
 * `id` is the COMPOSITE id the endpoint was addressed by, not the bare primary key: `3`
 * names two different people.
 *
 * `payment_treasury_transaction_id` is the voucher the pay endpoint just wrote, handed
 * over as a set relation — neither table has a column for it. Null on an edit, which sets
 * no such relation; read through relationLoaded() so no query is triggered.
 */
class PayrollRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isStaff = $this->resource instanceof EmployeePayroll;

        $person = $isStaff
            ? $this->employee?->user
            : $this->teacher?->employee?->user;

        return [
            'id' => ($isStaff ? 'EMP-' : 'TCH-').$this->id,
            'type' => $isStaff ? 'employee' : 'teacher',
            'branch_id' => $this->branch_id,
            'employee_id' => $isStaff ? $this->employee_id : $this->teacher?->employee_id,
            'teacher_id' => $isStaff ? null : $this->teacher_id,
            'staff_name' => $this->fullName($person),
            'month' => (int) $this->month,
            'year' => (int) $this->year,
            'base_salary_syp_new' => (float) ($isStaff ? $this->base_salary : $this->gross_salary),
            'bonuses_syp_new' => (float) ($isStaff ? $this->total_commissions : $this->bonus),
            'deductions_syp_new' => (float) ($isStaff ? $this->total_deductions : $this->deductions),
            // Teacher-only columns, reported as null for a staff row rather than as zero:
            // zero would claim the advance was nil when the concept does not exist there.
            'advance_syp_new' => $isStaff ? null : (float) $this->advance_amount,
            'previous_month_remainder_syp_new' => $isStaff ? null : (float) $this->previous_month_remainder,
            'net_syp_new' => (float) ($isStaff ? $this->net_pay : $this->net_salary),
            'status' => $this->status,
            'payment_treasury_transaction_id' => $this->relationLoaded('paymentLog')
                ? $this->paymentLog?->id
                : null,
        ];
    }

    /** `users` has no name column or accessor — only first/middle/last. */
    private function fullName(?User $user): ?string
    {
        return $user ? trim("{$user->first_name} {$user->last_name}") : null;
    }
}
