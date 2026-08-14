<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GetPayrollRequest;
use App\Interfaces\Admin\PayrollServiceInterface;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class PayrollController extends Controller
{
    public function __construct(private PayrollServiceInterface $payrollService) {}

    public function getPayroll(GetPayrollRequest $request): JsonResponse
    {
        $responsePayload = $this->payrollService->getPayrollSummary(
            $request->validated('month'),
            $request->validated('role'),
            $request->integer('page', 1)
        );

        return response()->json([
            'status' => true,
            'message' => 'Payroll summary retrieved successfully.',
            'data' => $responsePayload,
        ]);
    }

    public function downloadArchive(int $year, int $month)
    {
        // 1. Format the month string to match how we saved it (e.g., "12" -> "DEC")
        $monthString = strtoupper(Carbon::create()->month($month)->format('M')).'-'.$year;

        // 2. Define the exact path where the Redis worker saved the PDF
        $filePath = "archives/payrolls/{$year}/Master-Ledger-{$monthString}.pdf";

        // 3. Check if Redis has finished generating it
        if (! Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'status' => false,
                'message' => 'Archive not found. It may still be generating in the background.',
            ], 404);
        }

        // 4. Return the physical file as an API download response
        return Storage::disk('local')->download($filePath);
    }
}
