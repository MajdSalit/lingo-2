<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\FinanceServiceInterface;
use Override;

/**
 * Every value in this service is hardcoded from the Postman contract examples.
 * There are no invoice or salary tables yet, so nothing here reads the database.
 * Each stub carries a TO-DO marking exactly what it is waiting on.
 */
class FinanceService implements FinanceServiceInterface
{
    #[Override]
    public function getAllInvoices(int $perPage = 8): array
    {
        // TO-DO: until we make the table for the invoices sent by the accountant
        return [
            'items' => [
                ['invoiceId' => 'INV-001', 'date' => '2026-05-01T00:00:00Z', 'amount' => 1500,
                    'currency' => 'USD', 'status' => 'Pending',
                    'description' => 'Payment for course materials'],
                ['invoiceId' => 'INV-002', 'date' => '2026-05-04T00:00:00Z', 'amount' => 3000,
                    'currency' => 'USD', 'status' => 'Approved',
                    'description' => 'Monthly course installment.'],
                ['invoiceId' => 'INV-003', 'date' => '2026-05-05T00:00:00Z', 'amount' => 2500,
                    'currency' => 'USD', 'status' => 'Rejected',
                    'description' => 'Duplicate payment submission.'],
            ],
            // TO-DO: until we make the table for the invoices — real totals come from the query
            'pagination' => ['totalItems' => 115, 'pageSize' => $perPage,
                'currentPage' => 1, 'totalPages' => 15],
        ];
    }

    #[Override]
    public function getSalaries(array $filters): array
    {
        // TO-DO: until we make the table for (employee salaries)
        // $filters (page, limit, search, branchId, role, sortBy) is accepted and
        // deliberately ignored while the data is stubbed.
        return [
            'items' => [
                ['employeeId' => 1, 'name' => 'Ahmad Ali', 'role' => 'Teacher',
                    'branch' => 'branch-1', 'amount' => 500, 'currency' => 'USD',
                    'lastUpdateDate' => '2026-05-01T00:00:00Z'],
                ['employeeId' => 2, 'name' => 'Sara Hassan', 'role' => 'Secretary',
                    'branch' => 'branch-1', 'amount' => 400, 'currency' => 'USD',
                    'lastUpdateDate' => '2026-05-02T00:00:00Z'],
                ['employeeId' => 3, 'name' => 'Omar Khaled', 'role' => 'Accountant',
                    'branch' => 'branch-2', 'amount' => 450, 'currency' => 'USD',
                    'lastUpdateDate' => '2026-05-03T00:00:00Z'],
            ],
            // TO-DO: until we make the table for (employee salaries)
            'pagination' => ['totalItems' => 42, 'pageSize' => 10,
                'currentPage' => 1, 'totalPages' => 5],
        ];
    }

    #[Override]
    public function editSalary(int $employeeId, array $data): array
    {
        // TO-DO: until we make the table for (employee salaries).
        // Echoes the submitted values back and stamps the timestamp so the response
        // is at least self-consistent for the frontend.
        return [
            'employeeId' => $employeeId,
            'amount' => $data['amount'],
            'currency' => $data['currency'],
            'lastUpdateDate' => now()->toIso8601ZuluString(),
        ];
    }
}
