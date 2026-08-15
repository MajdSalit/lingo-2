<?php

namespace App\Services\Accountant;

use App\Enums\StaffNotificationType;
use App\Models\InventoryStock;
use App\Models\StaffNotification;
use App\Models\Student;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The write side of the staff feed. The read side is StaffFeedService, and there is
 * nothing in between: `staff_notifications` has no POST in the contract, because both of
 * its types are conditions this API detects for itself (spec §2.4).
 *
 * Undecorated and without an interface, the same treatment AuditLogger and
 * InventoryMovementService get. It is shared internals rather than an API surface, and an
 * interface would invite a Cached() layer around a write path. Laravel resolves the
 * concrete class on its own, so it needs no binding in AppServiceProvider either.
 *
 * The one thing every caller is allowed to assume: **nothing here throws.** A shelf
 * crossing its minimum is a side effect of a stock movement that has already committed,
 * and a refused claim is already on its way to a 403 — neither is a reason to turn a
 * correct answer into a 500 because the feed table was unreachable.
 */
class StaffNotifier
{
    /**
     * Bumped HERE rather than in CachedStaffFeedService, for the same reason
     * AuditLogger::VERSION_KEY is bumped inside the logger: both notification types are
     * written from OUTSIDE the pipeline that caches them — `low_stock` from
     * InventoryMovementService, `unpaid_student` from InventoryService — so no decorator
     * around StaffFeedServiceInterface is on the call path to notice.
     *
     * Spec §5 calls the audit counter "the one place this phase breaks the writes-bump-in-
     * the-decorator shape". It is in fact the second: without this bump a shelf could go
     * low and the branch's feed would keep serving the hour-old page that does not say so.
     * CachedStaffFeedService reads this same constant rather than repeating the string.
     */
    public const VERSION_KEY = 'staff_feed_version';

    /**
     * A shelf has just crossed its minimum (spec §2.4).
     *
     * Whether this is a crossing or merely a state is the CALLER's judgement, not this
     * class's — InventoryMovementService is the only place that knows the quantity before
     * the movement. This method writes whatever it is handed.
     *
     * @param  InventoryStock  $stock  already saved, so `quantity` is the post-movement figure
     */
    public function lowStock(InventoryStock $stock): ?StaffNotification
    {
        return $this->write(
            StaffNotificationType::LOW_STOCK,
            (int) $stock->branch_id,
            'InventoryItems',
            (string) $stock->inventory_item_id,
            fn () => $this->lowStockText($stock),
        );
    }

    /**
     * The arrears gate has just refused a claim (spec §2.4).
     *
     * Called from the refusal itself rather than after a transaction, because the refusal
     * commits nothing — see InventoryService::claimDeliverable().
     */
    public function unpaidStudent(Student $student, int $branchId, float $outstanding): ?StaffNotification
    {
        return $this->write(
            StaffNotificationType::UNPAID_STUDENT,
            $branchId,
            'Students',
            (string) $student->id,
            fn () => $this->unpaidStudentText($student, $outstanding),
        );
    }

    /**
     * One row, one cache bump, and no way out but a return value.
     *
     * The title and the message arrive as a CLOSURE rather than as two strings. Building
     * them reads relations — the item behind a stock row, the user behind a student — and
     * an argument is evaluated before the method it is passed to is entered, so composing
     * them at the call site would put a lazy-loading query outside this guard and hand the
     * caller the exception this class exists to swallow. AuditLogger's metadata argument
     * has the mirror-image rule for the mirror-image reason.
     *
     * @param  callable(): array{0: string, 1: string}  $text
     */
    private function write(
        StaffNotificationType $type,
        int $branchId,
        string $entityName,
        ?string $entityId,
        callable $text,
    ): ?StaffNotification {
        try {
            [$title, $message] = $text();

            $notification = StaffNotification::create([
                'branch_id' => $branchId,
                'type' => $type->value,
                'title' => $title,
                'message' => $message,
                'entity_name' => $entityName,
                'entity_id' => $entityId,
                // Unread. The feed sorts on it and PUT /tasks is the only write endpoint
                // in this phase, so nothing in the API marks one read yet.
                'read_at' => null,
            ]);

            $this->bump();

            return $notification;
        } catch (\Throwable $e) {
            try {
                Log::error('[StaffNotifier] FAILED to write a '.$type->value.' notification for branch '
                    .$branchId.' on '.$entityName.' #'.($entityId ?? 'n/a')
                    .'. The operation itself was NOT affected. Error: '.$e->getMessage());
            } catch (\Throwable) {
                // A logger that cannot log is still not a reason to break a stock movement
                // that has already committed.
            }

            return null;
        }
    }

    /** @return array{0: string, 1: string} */
    private function lowStockText(InventoryStock $stock): array
    {
        // withTrashed: the catalogue soft-deletes, and a retired entry still sitting on a
        // shelf would otherwise be reported as a nameless item number.
        $title = (string) ($stock->item()->withTrashed()->value('title') ?? 'Item #'.$stock->inventory_item_id);
        $quantity = (int) $stock->quantity;
        $minimum = (int) $stock->min_quantity;

        return [
            'Low stock: '.$title,
            $title.' has fallen to '.$quantity.' unit(s) at this branch, at or below its minimum of '
                .$minimum.'. Raise a supply request before it runs out.',
        ];
    }

    /** @return array{0: string, 1: string} */
    private function unpaidStudentText(Student $student, float $outstanding): array
    {
        // `users` has no `name` column — first/middle/last only, which is what the
        // full_name accessor assembles. Reading ->name here is the documented way to put
        // a null in front of the accountant.
        $name = (string) ($student->user?->full_name ?: 'Student #'.$student->id);
        $code = $student->student_code ? ' ('.$student->student_code.')' : '';

        return [
            'Unpaid student refused at the counter',
            $name.$code.' was refused a deliverable: '.number_format($outstanding, 2)
                .' SYP is still outstanding on their enrolment.',
        ];
    }

    private function bump(): void
    {
        // NOT deferred with DB::afterCommit(), unlike every other bump in this API, and
        // the difference is that both callers have already dealt with the transaction:
        // `low_stock` is written from inside an afterCommit callback of the movement's own
        // transaction, and `unpaid_student` from a refusal that opens none. Registering a
        // second deferral from a place where nothing is pending would simply run it
        // immediately, which is what this does anyway, while suggesting a transaction the
        // reader would then go looking for.
        try {
            // increment() on a missing key lands on 1, which equals the read default in
            // CachedStaffFeedService — so the first write would silently fail to
            // invalidate. add() first, with the TTL, moves the counter off that default.
            Cache::add(self::VERSION_KEY, 1, 3600);
            Cache::increment(self::VERSION_KEY);
        } catch (\Throwable $e) {
            Log::error('[StaffNotifier] wrote the notification but could not bump '
                .self::VERSION_KEY.'; the feed may be stale for up to an hour. Error: '.$e->getMessage());
        }
    }
}
