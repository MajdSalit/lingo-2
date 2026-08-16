<?php

namespace App\Decorators\Accountant\RegistrationReceiptService;

use App\Interfaces\Accountant\RegistrationReceiptServiceInterface;
use App\Models\RegistrationReceipt;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The caching layer of the registration-receipt pipeline, Logged(Cached(Base)).
 *
 * One read, cached; one write, which orphans THREE counters. The shape is
 * CachedInventoryService's, deliberately down to the bump() helper — this phase exists
 * partly to stop re-deriving an invalidation idiom that Phase 1 got wrong twice.
 */
class CachedRegistrationReceiptService implements RegistrationReceiptServiceInterface
{
    /** This subsystem's counter, named once so a typo cannot silently stop invalidating. */
    public const VERSION_KEY = 'registration_version';

    /**
     * The counters of the two domains a collection also writes into, spelled as the
     * decorators that own them spell them.
     *
     * Repeated as literals rather than referenced, because those decorators hold them as
     * literals too — but never re-derived at a call site. Spec §5 requires a collection
     * to orphan all three, and Phase 1 shipped a cross-service staleness bug by bumping
     * one counter of two. One name, one place, in this file.
     */
    private const STUDENT_FINANCE_VERSION_KEY = 'student_finance_version';

    private const TREASURY_VERSION_KEY = 'treasury_version';

    public function __construct(private RegistrationReceiptServiceInterface $innerService) {}

    /**
     * @param  string  ...$keys  version counters to orphan; defaults to the subsystem's own.
     */
    private function bump(string ...$keys): void
    {
        $keys = $keys === [] ? [self::VERSION_KEY] : $keys;

        // Deferred to the OUTERMOST commit. collect() runs inside the base service's own
        // DB::transaction, and bumping inside it would publish a new version key while
        // the write is still uncommitted — a concurrent reader would then repopulate the
        // cache from pre-commit state under that new key and serve it for the full hour.
        // afterCommit() also drops the bump on rollback, and runs the callback
        // immediately when no transaction is open, so the simple case is unchanged.
        DB::afterCommit(function () use ($keys) {
            foreach ($keys as $key) {
                // increment() on a missing key lands on 1, which equals the read default
                // below — so the first write would silently fail to invalidate. add()
                // first, with the TTL, guarantees the counter moves off the default.
                Cache::add($key, 1, 3600);
                Cache::increment($key);
            }
        });
    }

    public function index(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(self::VERSION_KEY, 1);
        $page = request()->integer('page', 1);
        // The branch comes from the ARGUMENT, not from the request: the query is
        // branch-scoped by hand and the argument changes between requests on one Octane
        // worker. The filters are hashed rather than interpolated — `search` is free
        // text, so an unhashed key would let any caller grow a Redis key at will.
        $key = "registration_receipts_v{$version}_{$branchId}_".md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->index($filters, $branchId, $perPage));
    }

    public function collect(int $receiptId, array $data, int $branchId, int $employeeId): RegistrationReceipt
    {
        $result = $this->innerService->collect($receiptId, $data, $branchId, $employeeId);

        // ALL THREE counters (spec §5). A collection moves the receipt out of the queue,
        // credits `student_course.paid` — so the dues list, the dues header and every
        // statement are stale — and puts cash in the drawer, so the treasury's
        // transaction list and daily stats are stale too. The decorators of those two
        // domains would bump their own counters if the payment went through their
        // pipelines; it deliberately does not (see the base service's constructor), which
        // is precisely why the promise is kept here instead of two layers down.
        $this->bump(self::VERSION_KEY, self::STUDENT_FINANCE_VERSION_KEY, self::TREASURY_VERSION_KEY);

        return $result;
    }
}
