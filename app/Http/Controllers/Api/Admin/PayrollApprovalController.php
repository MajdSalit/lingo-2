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
        // DEAD, AND FATAL IF REVIVED: approvePayroll() exists on neither
        // PayrollApprovalServiceInterface nor PayrollApprovalService, so this line is a
        // BadMethodCallException the moment it runs. Nothing runs it today — the only
        // payroll-approval route in routes/api.php is commented out, and it names
        // approveMonth() on this controller, which does not exist either, so approve() is
        // unreachable from anywhere. Whoever revives that route has to implement
        // approvePayroll() first; approveMonth() is the method the service really has, and
        // it takes an 'M-Y' month string, not a (domain, id) pair.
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
