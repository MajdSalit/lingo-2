<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Enums\BackupStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\IndexAuditLogsRequest;
use App\Http\Resources\Accountant\AuditLogResource;
use App\Http\Resources\Accountant\DatabaseBackupResource;
use App\Interfaces\Accountant\SystemServiceInterface;
use App\Services\Accountant\SystemBackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * System administration: the audit trail and the database backups (endpoints 4, 8 and 9
 * of the system folder).
 *
 * The trail has no write action and never will — audit_logs is append-only and is written
 * by AuditLogger from inside the operations it describes (spec §2.3). The backups have no
 * read-one and no download: storage/app is not web-reachable, and a full data dump of the
 * institute is the last file that should be fetchable with a token.
 *
 * Same shape as InventoryController: the service is constructor-injected, the caller's
 * branch is derived once, and an account with no employee record is turned away with 403
 * before any service call. The branch reaches the audit service as an argument rather than
 * a global scope, because AuditLog does not use BelongsToBranch (spec §4.1).
 *
 * **SystemBackupService is injected as a concrete class**, unlike every other service
 * behind this API. It has no interface on purpose (spec §4, §5): backups are not cached,
 * and an interface would put it in front of AccountantRouteCoverageTest's enumeration,
 * which requires a Logged(Cached(Base)) pipeline around every one it finds — a cache layer
 * over the one list that must never be stale. AuditLogger and StaffNotifier get the same
 * treatment for the same reason.
 */
class SystemController extends Controller
{
    public function __construct(
        private readonly SystemServiceInterface $systemService,
        private readonly SystemBackupService $backupService,
    ) {}

    private function branchId(Request $request): ?int
    {
        return $request->user()->employee?->branch_id;
    }

    private function noBranchResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized. Your account is not linked to a branch.',
        ], 403);
    }

    public function auditLogs(IndexAuditLogsRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->systemService->auditLogs(
            $request->only(['userId', 'action']),
            $branchId,
            $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'Audit logs retrieved successfully.',
            'data' => AuditLogResource::collection($page->items()),
            // Root-level sibling of `data`, matching the rest of the Accountant API.
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    /**
     * Take a backup now.
     *
     * The branch guard is the same one the trail uses even though the dump is
     * institute-wide (spec §4.1): the branch is not needed to take a backup, but an
     * account with no employee record is not staff, and `created_by` would have nothing to
     * point at. The column stays nullable for the scheduler that does not exist yet, which
     * is the caller that legitimately has no employee.
     *
     * A failed attempt answers 500 rather than a cheerful 200 with `status: failed` buried
     * in the payload — but it answers in the envelope and it carries the row, because the
     * attempt was recorded and the caller should be able to see the record of it.
     */
    public function createBackup(Request $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $backup = $this->backupService->create($request->user()->employee?->id);

        if ($backup->status === BackupStatus::FAILED) {
            return response()->json([
                'status' => false,
                'message' => 'The backup failed and was recorded as failed: '.$backup->error,
                'data' => new DatabaseBackupResource($backup),
            ], 500);
        }

        return response()->json([
            'status' => true,
            'message' => 'Backup created successfully.',
            'data' => new DatabaseBackupResource($backup),
        ], 201);
    }

    /**
     * Every backup attempt, newest first — institute-wide, and including the failures,
     * which are half the value of the list.
     */
    public function backups(Request $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->backupService->index($request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'message' => 'Backups retrieved successfully.',
            'data' => DatabaseBackupResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
