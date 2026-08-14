<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\PayrollServiceInterface;
use App\Models\EmployeePayroll;
use App\Models\TeacherPayroll;
use Carbon\Carbon;

class PayrollService implements PayrollServiceInterface
{
    public function getPayrollSummary(string $monthString, string $role, int $page): array
    {
        $date = Carbon::createFromFormat('M-Y', $monthString);
        $month = $date->month;
        $year = $date->year;

        // Route to the correct domain based on the request
        if ($role === 'Teacher') {
            return $this->getTeacherPayrollData($month, $year, $monthString, $role);
        }

        // Handle the regular Employees
        return $this->getEmployeePayrollData($month, $year, $monthString, $role);
    }

    private function getTeacherPayrollData(int $month, int $year, string $period, string $role): array
    {
        $query = TeacherPayroll::with('teacher.user')
            ->where('month', $month)
            ->where('year', $year)
            // 🛡️ THE VISIBILITY LOCK: Admins cannot see drafts!
            ->where('status', '!=', 'draft');

        // Clone the query so we don't mess up the pagination happening later
        $totalsData = (clone $query)->selectRaw('
            SUM(total_singular_sessions + total_plural_sessions) as totalSessions,
            SUM(gross_salary) as grossTotal,
            SUM(deductions) as deductions,
            SUM(net_salary) as netSalary
        ')->first();

        $totals = [
            'totalSessions' => (int) ($totalsData->totalSessions ?? 0),
            'grossTotal' => (float) ($totalsData->grossTotal ?? 0),
            'deductions' => (float) ($totalsData->deductions ?? 0),
            'netSalary' => (float) ($totalsData->netSalary ?? 0),
            'currency' => 'SYP',
        ];

        $paginator = $query->paginate(10);

        $items = $paginator->map(function ($payroll) {
            return [
                'payrollId' => $payroll->id, // Critical: Frontend needs this ID to trigger the Approve API
                'teacherId' => 'tch-'.str_pad($payroll->teacher_id, 7, '0', STR_PAD_LEFT),
                'teacherName' => $payroll->teacher->user->name,
                'totalSessions' => $payroll->total_singular_sessions + $payroll->total_plural_sessions,
                'grossTotal' => (float) $payroll->gross_salary,
                'deductions' => (float) $payroll->deductions,
                'netSalary' => (float) $payroll->net_salary,
                'status' => $payroll->status, // Let frontend see if it's pending vs approved
            ];
        });

        return $this->formatResponse($period, $role, $items, $totals, $paginator);
    }

    private function getEmployeePayrollData(int $month, int $year, string $period, string $role): array
    {
        $query = EmployeePayroll::with('employee.user')
            ->where('month', $month)
            ->where('year', $year)
            // 🛡️ THE VISIBILITY LOCK: Admins cannot see drafts!
            ->where('status', '!=', 'draft');

        $totals = [
            'grossTotal' => (float) $query->sum('base_salary') + (float) $query->sum('total_commissions'),
            'deductions' => (float) $query->sum('total_deductions'),
            'netSalary' => (float) $query->sum('net_pay'),
            'currency' => 'SYP',
        ];

        $paginator = $query->paginate(10);

        $items = $paginator->map(function ($payroll) {
            return [
                'payrollId' => $payroll->id, // Critical for Approval API
                'employeeId' => 'emp-'.str_pad($payroll->employee_id, 7, '0', STR_PAD_LEFT),
                'employeeName' => $payroll->employee->user->name,
                'baseSalary' => (float) $payroll->base_salary,
                'commissions' => (float) $payroll->total_commissions,
                'deductions' => (float) $payroll->total_deductions,
                'netSalary' => (float) $payroll->net_pay,
                'status' => $payroll->status,
            ];
        });

        return $this->formatResponse($period, $role, $items, $totals, $paginator);
    }

    // Helper method to keep our code DRY (Don't Repeat Yourself)
    private function formatResponse($period, $role, $items, $totals, $paginator): array
    {
        return [
            'period' => $period,
            'role' => $role,
            'items' => $items,
            'totals' => $totals,
            'pagination' => [
                'totalItems' => $paginator->total(),
                'pageSize' => $paginator->perPage(),
                'currentPage' => $paginator->currentPage(),
                'totalPages' => $paginator->lastPage(),
            ],
        ];
    }
}
