<?php

namespace App\Decorators\Accountant\SystemService;

use App\Interfaces\Accountant\SystemServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The outermost layer of the system pipeline, Logged(Cached(Base)).
 *
 * A pure pass-through today, and deliberately so rather than by omission. Every other
 * Logged decorator in this API logs its writes and lets its reads through untouched
 * (LoggedInventoryService says why: reads are served from cache most of the time and
 * logging them would bury the writes) — and this interface is reads only, because the
 * audit trail is written by AuditLogger, which logs its own failures.
 *
 * It exists so the pipeline shape stays uniform: every App\Interfaces\Accountant
 * interface resolves to its Logged decorator, and AccountantRouteCoverageTest enumerates
 * the directory to prove it. It is also where a system write, if one is ever added, gets
 * logged without touching the base service.
 */
class LoggedSystemService implements SystemServiceInterface
{
    public function __construct(private SystemServiceInterface $innerService) {}

    public function auditLogs(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->auditLogs($filters, $branchId, $perPage);
    }
}
