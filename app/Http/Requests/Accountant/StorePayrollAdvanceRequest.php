<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePayrollAdvanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Scoped to the caller's own branch, the pattern StoreTreasuryClosureRequest
        // already uses. A bare exists: rule let an accountant in branch A raise — and
        // approve — an advance for a branch-B employee, charged to A's drawer.
        $branchId = $this->user()?->employee?->branch_id;

        $employeeExists = Rule::exists('employees', 'id');
        // `teachers` carries no branch_id and no BelongsToBranch by design; a teacher
        // reaches its branch through its employee row, so the same scoping is applied one
        // join out. Leaving it institute-wide would keep the branch-B hole open on the
        // teacher side of the very same request.
        $teacherExists = Rule::exists('teachers', 'id');

        if ($branchId !== null) {
            $employeeExists->where('branch_id', $branchId);
            $teacherExists->where(fn ($query) => $query->whereIn(
                'employee_id',
                fn ($sub) => $sub->select('id')->from('employees')->where('branch_id', $branchId)
            ));
        }

        // A caller with no branch is not scoped here on purpose: the controller answers
        // the canonical 403 "not linked to a branch" before the service is reached, and no
        // advance is written either way. Scoping to a null branch would turn that into a
        // 422 blaming employee_id, which is the wrong story for the frontend to tell.

        return [
            // An advance goes to a staff member or a teacher, never both — the columns
            // are separate and nullable, so exactly one of the two must be named.
            // required_without alone only forced "at least one"; naming both wrote both
            // columns and PayrollAdvanceResource then silently preferred the employee.
            'employee_id' => [
                'required_without:teacher_id', 'prohibits:teacher_id', 'integer', $employeeExists,
            ],
            'teacher_id' => [
                'required_without:employee_id', 'prohibits:employee_id', 'integer', $teacherExists,
            ],
            // gt:0, not min:0 — a zero advance is a treasury voucher for nothing.
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
