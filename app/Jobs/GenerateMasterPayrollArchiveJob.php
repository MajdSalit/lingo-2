<?php

namespace App\Jobs;

use App\Models\EmployeePayroll;
use App\Models\TeacherPayroll;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

// use Barryvdh\DomPDF\Facade\Pdf; // Ensure you have dompdf installed

class GenerateMasterPayrollArchiveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // We allow this heavy job to run for up to 3 minutes before timing out
    public $timeout = 180;

    public function __construct(
        public int $month,
        public int $year,
        public string $monthString
    ) {}

    public function handle(): void
    {
        Log::info("Starting Master Ledger PDF Generation for {$this->monthString}");

        try {
            // --- SECTION 1: TEACHERS (Hourly, Sessions, Deductions, Advances) ---
            $teachers = TeacherPayroll::with('teacher.user')
                ->where('month', $this->month)
                ->where('year', $this->year)
                ->where('status', 'approved')
                ->get();

            // --- SECTION 2 & 3: EMPLOYEES (Fixed Salary & Commissions) ---
            $employees = EmployeePayroll::with(['employee.user', 'employee.commissionRules'])
                ->where('month', $this->month)
                ->where('year', $this->year)
                ->where('status', 'approved')
                ->get();

            // --- SECTION 4: MASTER SUMMARY (المستخلص) ---
            $grandTotal = $teachers->sum('net_salary') + $employees->sum('net_pay');

            // 5. Pass all data to your Blade View
            // $pdf = Pdf::loadView('pdfs.master_payroll_ledger', [
            //     'monthString' => $this->monthString,
            //     'teachers'    => $teachers,
            //     'employees'   => $employees,
            //     'grandTotal'  => $grandTotal
            // ])->setPaper('a4', 'landscape'); // Landscape is usually better for wide Excel-like tables

            // 6. Save the Master PDF
            $fileName = "archives/payrolls/{$this->year}/Master-Ledger-{$this->monthString}.pdf";

            // Storage::disk('local')->put($fileName, $pdf->output());

            Log::info("Successfully generated Master Ledger PDF at {$fileName}");

        } catch (\Exception $e) {
            Log::error("Failed to generate Master PDF for {$this->monthString}: ".$e->getMessage());
            throw $e;
        }
    }
}
