<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\IndexAuditLogsRequest;
use App\Http\Resources\Accountant\AuditLogResource;
use App\Interfaces\Accountant\SystemServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * System administration: the audit trail (endpoint 4 of the system folder).
 *
 * There is no write action here and there will not be one — audit_logs is append-only and
 * is written by AuditLogger from inside the operations it describes (spec §2.3).
 *
 * Same shape as InventoryController: the interface is constructor-injected, the caller's
 * branch is derived once, and an account with no employee record is turned away with 403
 * before any service call. The branch reaches the service as an argument rather than a
 * global scope, because AuditLog does not use BelongsToBranch (spec §4.1).
 */
class SystemController extends Controller
{
    public function __construct(
        private readonly SystemServiceInterface $systemService,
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
}
