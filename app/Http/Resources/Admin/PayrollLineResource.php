<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One payroll line — a list item of `GET /getPayroll`, or the single line
 * `GET /getPayrollDetails/{teacherId}` is built around.
 *
 * The service hands over a plain array under neutral `id`/`name` keys; the contract
 * names them per role (`teacherId`/`teacherName`, `employeeId`/`employeeName`), so the
 * rename lives here rather than forcing the service to carry two spellings of the same
 * two values.
 *
 * `totalHours` and `hourRate` are DERIVED figures (spec §3) — reported, never paid, and
 * never read back in as input.
 */
class PayrollLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $row = (array) $this->resource;

        $isTeacher = ($row['role'] ?? 'Teacher') === 'Teacher';

        $identity = $isTeacher
            ? ['teacherId' => $row['id'] ?? null, 'teacherName' => $row['name'] ?? null]
            : ['employeeId' => $row['id'] ?? null, 'employeeName' => $row['name'] ?? null];

        $line = $identity + [
            'totalHours' => (float) ($row['totalHours'] ?? 0),
            'hourRate' => (float) ($row['hourRate'] ?? 0),
            'grossTotal' => (float) ($row['grossTotal'] ?? 0),
            'deductions' => (float) ($row['deductions'] ?? 0),
            'netSalary' => (float) ($row['netSalary'] ?? 0),
            'currency' => $row['currency'] ?? 'SYP',
            'sessions' => $row['sessions'] ?? null,
            'viewUrl' => $row['viewUrl'] ?? null,
        ];

        // Present on the details response only.
        if (array_key_exists('period', $row)) {
            $line['period'] = $row['period'];
        }

        if (array_key_exists('dailyLogs', $row)) {
            $line['dailyLogs'] = $row['dailyLogs'];
        }

        return $line;
    }
}
