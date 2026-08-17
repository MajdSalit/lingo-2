<?php

namespace App\Interfaces\Admin;

use App\Models\EmployeeLedger;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Bonuses are commissions (spec §1 decision 6): rows in `employee_ledgers`, the same
 * table the Accountant's commission crediting writes into.
 */
interface BonusServiceInterface
{
    public function index(int $branchId, int $perPage = 10): LengthAwarePaginator;

    public function store(int $branchId, int $employeeId, array $data): EmployeeLedger;

    public function update(int $branchId, int $id, array $data): EmployeeLedger;

    public function destroy(int $branchId, int $id): void;
}
