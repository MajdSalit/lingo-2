<?php

namespace App\Interfaces\Admin;

use App\Models\AdminTreasuryLog;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Admin "Finanace" cashbox (spec §5.2).
 *
 * Two treasuries are in play and they are NOT the same drawer:
 *  - `admin_treasuries` / `admin_treasury_logs` — the admin's own cashbox, read by
 *    index() and written by storeTransaction().
 *  - `main_treasuries` / `main_treasury_logs` — the accountant's operational drawer,
 *    read (never written) by accountantCashbox() and debited by handover().
 *
 * The cashbox is the ONE area exempt from the phase's SYP-only ruling: its USD fields
 * are backed by real columns on `main_treasury_logs` (spec §1 decision 9).
 */
interface CashboxServiceInterface
{
    /**
     * The admin's own cashbox: summary card plus the paginated log.
     *
     * @return array{summary: array<string, mixed>, paginator: LengthAwarePaginator}
     */
    public function index(int $branchId, int $employeeId, int $perPage = 10): array;

    /** One admin-cashbox movement: log row and balance, together or not at all. */
    public function storeTransaction(int $branchId, int $employeeId, array $data): AdminTreasuryLog;

    /**
     * The accountant handing the day's cash up to the admin.
     *
     * @return array<string, mixed>
     */
    public function handover(int $branchId, int $employeeId, array $data): array;

    /**
     * The accountant's drawer, same shape as index(). Read-only.
     *
     * @return array{summary: array<string, mixed>, paginator: LengthAwarePaginator}
     */
    public function accountantCashbox(int $branchId, int $perPage = 10): array;
}
