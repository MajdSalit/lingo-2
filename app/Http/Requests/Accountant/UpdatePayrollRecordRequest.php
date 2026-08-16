<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Correcting one payslip — `PUT /payroll/records/{id}`.
 *
 * Every figure is optional and an absent key is left alone: this is a correction of one
 * or two numbers, not a replacement of the row, and treating a missing key as zero would
 * wipe a deduction nobody mentioned.
 *
 * Two groups of keys are DECLARED here only so they survive validated() and reach the
 * service, which refuses them:
 *
 * - `sypOld` / `sypOldAmount`, the cancelled currency (spec §2.2).
 * - `hourlyRateSYPNew` / `hoursWorked`. No payroll table has an hourly rate or an hours
 *   column — this project pays teachers per session — so the service answers 422 naming
 *   the field that IS stored. Stripping them silently would tell an accountant the rate
 *   was saved when nothing anywhere holds it.
 *
 * The record and the branch come from outside the body: the record from the URL, the
 * branch from the authenticated employee.
 */
class UpdatePayrollRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Base pay, whichever column the row spells it in: `base_salary` for a staff
            // payslip, `gross_salary` for a teacher's. The service maps by prefix.
            'baseSalarySYPNew' => ['nullable', 'numeric', 'min:0'],
            'bonusesSYPNew' => ['nullable', 'numeric', 'min:0'],
            'deductionsSYPNew' => ['nullable', 'numeric', 'min:0'],
            // Accepted, then refused by the service. See the class docblock.
            'hourlyRateSYPNew' => ['nullable', 'numeric'],
            'hoursWorked' => ['nullable', 'numeric'],
            'sypOld' => ['nullable', 'numeric'],
            'sypOldAmount' => ['nullable', 'numeric'],
        ];
    }
}
