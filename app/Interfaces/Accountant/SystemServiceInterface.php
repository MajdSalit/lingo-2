<?php

namespace App\Interfaces\Accountant;

use Illuminate\Pagination\LengthAwarePaginator;

/**
 * System-administration reads for the accountant (endpoint 4 of the system folder).
 *
 * Read-only on purpose, and it is the reason this is the one Accountant interface whose
 * Cached layer never bumps anything: the trail is written by AuditLogger, which is
 * undecorated and bumps `audit_version` itself (spec §5). Nothing may reach audit_logs
 * through here — the table is append-only, with no update and no delete path anywhere in
 * the codebase.
 *
 * Branch handling is EXPLICIT (spec §4.1): AuditLog does not use BelongsToBranch, so the
 * caller's branch is passed in and the predicate is written by hand — the caller's own
 * branch PLUS the rows that have none, which is what a console or scheduled operation
 * leaves behind. An accountant who cannot see those has an audit trail with holes in it
 * exactly where nobody was signed in.
 *
 * Signatures are final: the Cached and Logged decorators are written against this shape,
 * and a method whose signature moves afterwards is a method those layers stop covering.
 */
interface SystemServiceInterface
{
    /**
     * The audit trail, newest first, narrowed to the caller's branch and the branchless
     * rows, and optionally to one actor and one action.
     *
     * @param  array{userId?: int|string|null, action?: string|null}  $filters
     */
    public function auditLogs(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator;
}
