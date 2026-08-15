<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class ExportReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'report_type' => ['required', 'string', 'in:treasury,students,payroll,summary'],
            'file_format' => ['required', 'string', 'in:excel,pdf'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'start_date' => ['required', 'date'],
            // Inclusive window, so a single-day export is start == end.
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ];
    }
}
