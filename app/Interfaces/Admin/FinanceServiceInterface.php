<?php

namespace App\Interfaces\Admin;

interface FinanceServiceInterface
{
    public function getAllInvoices(int $perPage = 8): array;

    public function getSalaries(array $filters): array;

    public function editSalary(int $employeeId, array $data): array;
}
