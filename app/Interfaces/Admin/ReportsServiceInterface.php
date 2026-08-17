<?php

namespace App\Interfaces\Admin;

use App\Models\Announcement;
use App\Models\Complaint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * The Reports folder of the Admin "Finanace" contract (spec §5.3).
 *
 * Nine methods: the three computed reads, complaint triage, and announcement CRUD.
 * They share one interface because the Postman folder groups them (spec §4.1) — they
 * are not all reports, and the permissions phase will want them in three groups.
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

    /** The branch's complaints, newest first. */
    public function complaints(int $branchId, int $perPage = 10): LengthAwarePaginator;

    /**
     * Triage one complaint. `$status` arrives in the contract's Title Case and is
     * lowercased here to match the column's enum; `$employeeId` is the acting employee,
     * because `complaints.resolved_by` constrains `employees`, not `users`.
     */
    public function resolveComplaint(int $branchId, int $id, string $status, int $employeeId): Complaint;

    /**
     * The caller's branch PLUS the institute-wide rows: `announcements.branch_id` is
     * nullable by design, and this is the one read in this phase that deliberately
     * crosses the branch boundary (spec §5.3). Unpaginated — the contract's example
     * carries `items` and nothing else.
     */
    public function announcements(int $branchId): Collection;

    /** `$adminUserId` is a `users` id: `announcements.admin_id` constrains `users`. */
    public function storeAnnouncement(int $branchId, int $adminUserId, array $data): Announcement;

    public function updateAnnouncement(int $branchId, int $id, array $data): Announcement;

    public function deleteAnnouncement(int $branchId, int $id): void;
}
