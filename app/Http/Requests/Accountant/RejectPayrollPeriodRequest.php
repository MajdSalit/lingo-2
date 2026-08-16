<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Refusing a month — `PUT /payroll/consolidated/{period}/reject`.
 *
 * The reason is REQUIRED. `payroll_periods.rejection_reason` is the only record anywhere
 * of why a branch's payroll was sent back, it is cleared the moment the sheet is
 * resubmitted, and a rejection with no reason leaves the accountant re-submitting the same
 * figures to find out what was wrong with them.
 *
 * The period and the branch both come from outside the body — the period from the URL,
 * the branch from the authenticated employee.
 */
class RejectPayrollPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
