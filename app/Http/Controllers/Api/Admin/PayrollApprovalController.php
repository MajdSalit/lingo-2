<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Interfaces\Admin\PayrollApprovalServiceInterface;
use Illuminate\Http\JsonResponse;

class PayrollApprovalController extends Controller
{
    public function __construct(private PayrollApprovalServiceInterface $approvalService) {}

    public function approve(string $domain, int $id): JsonResponse
    {
        // 1. Validate domain
        if (! in_array($domain, ['teacher', 'employee'])) {
            return response()->json(['status' => false, 'message' => 'Invalid domain'], 400);
        }

        // 2. Execute business logic via Service
        $success = $this->approvalService->approvePayroll($domain, $id);

        if (! $success) {
            return response()->json(['status' => false, 'message' => 'Payroll not found or cannot be approved.'], 404);
        }

        return response()->json([
            'status' => true,
            'message' => ucfirst($domain).' payroll approved successfully. PDF generation started.',
        ]);
    }
}
