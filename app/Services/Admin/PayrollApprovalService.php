<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\PayrollApprovalServiceInterface;
use App\Jobs\GenerateMasterPayrollArchiveJob;
use App\Models\EmployeePayroll;
use App\Models\TeacherPayroll;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PayrollApprovalService implements PayrollApprovalServiceInterface
{
    public function approveMonth(string $monthString): array
    {
        $date = Carbon::createFromFormat('M-Y', $monthString);
        $month = $date->month;
        $year = $date->year;

        try {
            return DB::transaction(function () use ($month, $year, $monthString) {

                // 1. Bulk Update Teachers (1 Query)
                $teacherUpdatedCount = TeacherPayroll::where('month', $month)
                    ->where('year', $year)
                    ->where('status', 'pending_approval')
                    ->update(['status' => 'approved']);

                // 2. Bulk Update Employees (1 Query)
                $employeeUpdatedCount = EmployeePayroll::where('month', $month)
                    ->where('year', $year)
                    ->where('status', 'pending_approval')
                    ->update(['status' => 'approved']);

                $totalApproved = $teacherUpdatedCount + $employeeUpdatedCount;

                // 3. Dispatch the Single Master PDF Job to Redis
                if ($totalApproved > 0) {
                    GenerateMasterPayrollArchiveJob::dispatch($month, $year, $monthString);
                }

                return [
                    'success' => true,
                    'count' => $totalApproved,
                ];
            });

        } catch (\Exception $e) {
            Log::error("Batch Approval Failed for {$monthString}: ".$e->getMessage());

            return ['success' => false, 'count' => 0];
        }
    }
}
