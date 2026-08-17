<?php

namespace App\Interfaces\Admin;

use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Reports folder of the Admin "Finanace" contract (spec §5.3).
 *
 * Only the three read endpoints of task 6 are declared here. Task 7 adds the six
 * announcement and complaint methods to this same interface, because the Postman
 * folder groups them together (spec §4.1) — leave room below rather than starting a
 * second interface for the same folder.
 *
 * Every figure these methods produce is SYP-new. The contract's examples say USD and
 * are overridden by spec §1 decision 9.
 */
interface ReportsServiceInterface
{
    /** Four computed cards plus two trailing-12-month charts. */
    public function overview(int $branchId): array;

    /** One row per month over the trailing 12, newest first. */
    public function financial(int $branchId, int $perPage = 10): LengthAwarePaginator;

    /** Current stock per item with its signed net movement over the filter's window. */
    public function inventory(int $branchId, string $filter, int $perPage = 10): LengthAwarePaginator;

    // Task 7 extends this interface with complaints(), resolveComplaint(),
    // announcements(), storeAnnouncement(), updateAnnouncement(), deleteAnnouncement().
}
