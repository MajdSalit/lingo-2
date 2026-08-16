<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Disbursing one payslip — `POST /payroll/records/{id}/pay`.
 *
 * There is deliberately no amount. The payslip's own net is what is handed over: it is
 * the number both sides already agreed on, and accepting a second one here would invent a
 * partial-salary concept that no column in either payroll table records.
 *
 * The cancelled currency's legs are declared so they survive validated() and reach the
 * service, which refuses a non-zero value with a 422 (spec §2.2) rather than dropping it.
 */
class PayPayrollRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Overrides the voucher's default narration; the amount is never taken here.
            'description' => ['nullable', 'string', 'max:255'],
            'sypOld' => ['nullable', 'numeric'],
            'sypOldAmount' => ['nullable', 'numeric'],
        ];
    }
}
