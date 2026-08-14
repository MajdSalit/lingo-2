<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EditSalaryRequest;
use App\Http\Requests\Admin\GetSalariesRequest;
use App\Interfaces\Admin\FinanceServiceInterface;
use Illuminate\Http\JsonResponse;

/**
 * All three endpoints return contract-shaped stub data — there are no invoice or
 * salary tables yet. See FinanceService for the TO-DO markers.
 */
class FinanceController extends Controller
{
    public function __construct(
        private readonly FinanceServiceInterface $financeService,
    ) {}

    public function getAllInvoices(): JsonResponse
    {
        $invoices = $this->financeService->getAllInvoices(8);

        return response()->json([
            'status' => true,
            'message' => 'Invoices retrieved successfully.',
            'data' => [
                'items' => array_map(
                    fn (array $invoice) => $invoice + [
                        'downloadUrl' => url("/api/invoices/{$invoice['invoiceId']}/download"),
                        'previewUrl' => url("/api/invoices/{$invoice['invoiceId']}/preview"),
                    ],
                    $invoices['items']
                ),
                'pagination' => $invoices['pagination'],
            ],
        ], 200);
    }

    public function getSalaries(GetSalariesRequest $request): JsonResponse
    {
        $salaries = $this->financeService->getSalaries($request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Salaries retrieved successfully.',
            'data' => [
                'items' => array_map(
                    fn (array $salary) => $salary + [
                        'editUrl' => url("/api/editSalary/{$salary['employeeId']}"),
                    ],
                    $salaries['items']
                ),
                'pagination' => $salaries['pagination'],
            ],
        ], 200);
    }

    public function editSalary(EditSalaryRequest $request, int $employeeId): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Salary updated successfully.',
            'data' => $this->financeService->editSalary($employeeId, $request->validated()),
        ], 200);
    }
}
