<?php

namespace App\Decorators\Accountant\CourseBatchService;

use App\Interfaces\Accountant\CourseBatchServiceInterface;
use App\Models\CourseBatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the courses pipeline, Logged(Cached(Base)).
 *
 * Its own counter rather than the inventory subsystem's shared one (spec §5): a batch
 * being opened has nothing to do with a shelf moving, and one counter across both would
 * make every stock adjustment throw away the course list as well.
 */
class CachedCourseBatchService implements CourseBatchServiceInterface
{
    /**
     * `courses_version`, per spec §5. A constant rather than a literal repeated at each
     * use, so the reader and the writer cannot drift apart over a typo — the same reason
     * AuditLogger::VERSION_KEY exists.
     */
    public const VERSION_KEY = 'courses_version';

    public function __construct(private CourseBatchServiceInterface $innerService) {}

    private function bump(): void
    {
        // Deferred to the OUTERMOST commit. createBatch() writes the batch, its sessions
        // and their lesson plans inside one transaction, and bumping in there would
        // publish a new version key while the rows are still uncommitted — a concurrent
        // reader would repopulate the cache from pre-commit state under that new key and
        // serve it for the full hour. afterCommit() also drops the bump when the
        // generation rolls back, which is exactly right: there is no new cohort to show.
        DB::afterCommit(function () {
            // increment() on a missing key lands on 1, which equals the read default
            // below — so the very first write would silently fail to invalidate. add()
            // first, with the TTL, moves the counter off that default.
            Cache::add(self::VERSION_KEY, 1, 3600);
            Cache::increment(self::VERSION_KEY);
        });
    }

    public function courses(int $branchId): array
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        // $branchId belongs in the key and is the whole of what varies: the read is
        // branch-scoped by hand, and under Octane this decorator is handed a different
        // branch on successive requests. Phase 1 shipped exactly that leak on the
        // treasury keys, and here it would show one branch's course list — and its
        // expected revenue — to another.
        //
        // No page in the key, per spec §5: the endpoint returns the branch's whole
        // catalogue in one response, because the stats it carries are only true of the
        // full set. There is nothing to read request()->integer('page') for.
        return Cache::remember(
            "courses_v{$version}_{$branchId}",
            3600,
            fn () => $this->innerService->courses($branchId)
        );
    }

    public function createBatch(array $data, int $branchId, int $employeeId): CourseBatch
    {
        $result = $this->innerService->createBatch($data, $branchId, $employeeId);
        // A new cohort moves `batches_count` on the course it runs, which is on the very
        // page this class caches for an hour.
        $this->bump();

        return $result;
    }

    public function contractPdf(int $courseId): array
    {
        // Deliberately NOT cached. The payload's `expires_at` is three hours from the
        // moment it is built, so a cached copy would hand out a link that expires earlier
        // than it claims — and once the PDF is really rendered, a cached URL would point
        // at a file the next render replaced.
        return $this->innerService->contractPdf($courseId);
    }
}
