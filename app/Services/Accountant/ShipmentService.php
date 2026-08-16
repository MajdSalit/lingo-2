<?php

namespace App\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\InventoryAdjustmentType;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\ShipmentServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentReceiptConfirmation;
use App\Services\AuditLogger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * Shipments: the board, the dispatch note, and the ladder that actually moves the units.
 *
 * Nothing here writes `inventory_stocks.quantity`. Every movement goes through
 * InventoryMovementService::applyMany(), which owns the total lock order of spec §2.4 —
 * ascending `inventory_item_id`, then `branch_id`. That is deliberately NOT re-sorted or
 * second-guessed here: two writers with two different total orders is precisely the
 * inversion that produced Phase 1's two deadlocks, one of them confirmed with a real
 * ERROR 1205 lock wait timeout.
 */
class ShipmentService implements ShipmentServiceInterface
{
    /**
     * The contract's 400 body, verbatim from the `خطأ - رجوع لحالة سابقة ممنوع` example:
     * "you cannot go back to an earlier shipping state". It says *back*, so it is used
     * only for moves that actually go back.
     */
    private const BACKWARDS_TRANSITION_MESSAGE = 'لا يمكن التراجع إلى حالة شحن سابقة';

    /**
     * A move that is not backwards but is still not on the ladder: skipping a rung
     * (pending → delivered), or leaving a terminal state. The contract does not
     * illustrate these, and reusing its "you cannot go back" wording for them would tell
     * the caller something untrue about what they did.
     *
     * Skipping matters most: it would put units on the target's shelf that were never
     * taken off the source's, which is the one way this subsystem can invent stock.
     */
    private const OFF_LADDER_MESSAGE = 'لا يمكن الانتقال إلى هذه الحالة من الحالة الحالية للشحنة.';

    /** Ladder position, for telling a move backwards from a move sideways. */
    private const LADDER = [
        ShipmentStatus::PENDING->value => 0,
        ShipmentStatus::IN_TRANSIT->value => 1,
        ShipmentStatus::DELIVERED->value => 2,
    ];

    public function __construct(
        private readonly InventoryMovementService $movements,
        private readonly TreasuryServiceInterface $treasuryService,
        // Defaulted to the class the container injects anyway, so the hand-built
        // instances in the unit tests keep working unchanged; a class-typed parameter is
        // still resolved through make() when the binding builds this service.
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function list(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = Shipment::query()
            ->with(['sourceBranch', 'targetBranch', 'items.item' => fn ($q) => $q->withTrashed()])
            // By id, not by created_at: two shipments raised in the same second by the
            // same approval batch would otherwise come back in whatever order the engine
            // felt like, and page 2 could repeat a row from page 1.
            ->latest('id');

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['branchId'])) {
            $branchId = (int) $filters['branchId'];

            // Grouped, not chained: an ungrouped orWhere would escape any predicate added
            // above it — the status filter here — and quietly widen the page.
            $query->where(fn ($q) => $q
                ->where('source_branch_id', $branchId)
                ->orWhere('target_branch_id', $branchId));
        }

        return $query->paginate($perPage);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function create(array $data, int $branchId, int $employeeId): Shipment
    {
        // Spec §2.2: you ship OUT of your own branch. A shipment raised against somebody
        // else's source would take units off their shelf on a dispatch they never agreed
        // to — and they are the only branch allowed to dispatch it, so they could not
        // even decline it except by cancelling.
        if (isset($data['sourceBranchId']) && (int) $data['sourceBranchId'] !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only raise shipments out of your own branch.'
            );
        }

        $target = $this->resolveTargetBranch($data, $branchId);
        $lines = $this->resolveLines($data['items'] ?? []);

        return DB::transaction(function () use ($data, $branchId, $employeeId, $target, $lines) {
            $shipment = Shipment::create([
                // `code` is unique and NOT NULL but the contract's value is derived from
                // the row id, which does not exist until the insert has run. Rewritten
                // two lines down, inside the same transaction, so the placeholder is
                // never visible to anyone.
                'code' => 'SHP-'.Str::uuid(),
                'source_branch_id' => $branchId,
                'target_branch_id' => $target->id,
                'transfer_type' => $this->transferType($branchId, $target->id)->value,
                'status' => ShipmentStatus::PENDING->value,
                'shipping_fee_usd' => (float) ($data['shippingFeeUSD'] ?? 0),
                // Recomputed from the lines, never taken from the body (spec §3.5): a
                // client-supplied total is a third number free to disagree with the two
                // it sums.
                'items_value_usd' => $lines->sum(fn (array $line) => $line['quantity'] * $line['unit_cost_usd']),
                'items_summary' => $data['itemsSummary'] ?? $this->summarise($lines),
                'carrier' => $data['carrier'] ?? null,
                'tracking_no' => $data['trackingNo'] ?? null,
                'created_by' => $employeeId,
            ]);

            $shipment->update(['code' => 'SHP-'.$shipment->id]);

            foreach ($lines as $line) {
                ShipmentItem::create([
                    'shipment_id' => $shipment->id,
                    'inventory_item_id' => $line['inventory_item_id'],
                    'quantity' => $line['quantity'],
                    // Frozen at line creation, for the same reason as Phase 1's
                    // rate_used: a shipment valued a year later must show the cost that
                    // applied when it moved, not today's catalogue price.
                    'unit_cost_usd' => $line['unit_cost_usd'],
                ]);
            }

            return $this->withContext($shipment);
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function updateStatus(int $id, string $newStatus, int $branchId, int $employeeId): Shipment
    {
        $target = ShipmentStatus::tryFrom($newStatus);

        if ($target === null) {
            // Unreachable through the FormRequest, which pins the enum's values. Reached
            // by a direct service call, and a null here would fall through every match()
            // below as "no side effects" and silently write a status nothing can read.
            throw ValidationException::withMessages([
                'status' => 'Unknown shipment status "'.$newStatus.'".',
            ]);
        }

        // Read once, unlocked, purely to work out WHICH stock rows this transition wants.
        // The row is re-read under its own lock inside the transaction and every guard is
        // re-run there, so a shipment that changed state in between is refused rather
        // than acted on twice.
        $shipment = Shipment::with('items')->findOrFail($id);

        $this->assertBranchMay($shipment, $target, $branchId);
        $this->assertLadderAllows($shipment->status, $target);

        return DB::transaction(function () use ($shipment, $target, $branchId, $employeeId) {
            // ---- CANONICAL LOCK ORDER: stock -> shipment -> treasury ------------------
            // In that order, every time. Phase 1 inverted an order twice and InnoDB broke
            // both cycles by killing a transaction mid-write. applyMany() takes the stock
            // rows and owns the order WITHIN them (§2.4) — it is not this method's job to
            // sort them, and doing so here would be a second total order.
            $movements = $this->movementsFor($shipment, $target);

            if ($movements !== []) {
                $this->movements->applyMany($movements, $employeeId);
            }

            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            // Both guards again, now that the row cannot move under us. A locking read
            // sees the latest committed row rather than this transaction's snapshot, so a
            // concurrent dispatch that won the race is visible here and this one rolls
            // back — including the stock it moved a few lines up.
            $this->assertBranchMay($locked, $target, $branchId);
            $this->assertLadderAllows($locked->status, $target);

            // Read off the LOCKED row before it is written, so the line records the
            // status this transition actually moved away from rather than the one the
            // unlocked read at the top of the method happened to see.
            $previousStatus = $locked->status instanceof ShipmentStatus
                ? $locked->status->value
                : $locked->status;

            $changes = ['status' => $target->value];

            if ($target === ShipmentStatus::IN_TRANSIT) {
                $changes['dispatched_at'] = now();

                // Treasury last, and only now that the stock and the shipment row are
                // both held. §2.5: the carrier is engaged at dispatch, so that is when
                // the expense is real.
                if ($log = $this->bookShippingFee($locked, $employeeId)) {
                    $changes['treasury_log_id'] = $log;
                }
            }

            if ($target === ShipmentStatus::DELIVERED) {
                $changes['delivered_at'] = now();
            }

            $locked->update($changes);

            $this->audit->record(
                AuditAction::UPDATE_SHIPMENT_STATUS->value,
                'Shipments',
                (string) $locked->id,
                [
                    'from' => $previousStatus,
                    'to' => $target->value,
                    'branch_id' => $branchId,
                    'treasury_log_id' => $changes['treasury_log_id'] ?? null,
                ],
            );

            return $this->withContext($locked);
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function confirmReceipt(array $data, int $branchId, int $employeeId): ShipmentReceiptConfirmation
    {
        $trackingNo = trim((string) ($data['trackingNo'] ?? ''));

        if ($trackingNo === '') {
            // The whole row is keyed on this number; a confirmation without one asserts
            // nothing anybody could ever reconcile.
            throw ValidationException::withMessages([
                'trackingNo' => 'A receipt confirmation must carry the tracking number off the waybill.',
            ]);
        }

        $shipment = $this->resolveByTrackingNo($trackingNo, $branchId);

        return DB::transaction(function () use ($data, $trackingNo, $shipment, $branchId, $employeeId) {
            $confirmation = ShipmentReceiptConfirmation::create([
                // Rewritten from the row id two lines down, inside the same transaction,
                // the way create() mints a shipment code — `code` is unique and NOT NULL
                // but the contract's value does not exist until the insert has run.
                'code' => 'SHPCNF-'.Str::uuid(),
                'tracking_no' => $trackingNo,
                // Null when the number matched nothing. NOT an error: the paper beats
                // the row often enough that refusing would send the clerk away with
                // nothing recorded (spec §2.10).
                'shipment_id' => $shipment?->id,
                // The CONFIRMING branch — the receiving end, never the body's.
                'branch_id' => $branchId,
                // As typed, because it may name a destination with no branch row here.
                'destination_branch' => $data['destinationBranch'] ?? null,
                'carrier' => $data['carrier'] ?? null,
                'notes' => $data['notes'] ?? null,
                'confirmed_by' => $employeeId,
            ]);

            $confirmation->update(['code' => 'SHPCNF-'.$confirmation->id]);

            // Nothing on the shipment is written. The ladder move stays the target
            // branch's explicit act (spec §2.10), so this is a second record to
            // reconcile, not an overwrite of the first.
            $this->audit->record(
                AuditAction::CONFIRM_SHIPMENT_RECEIPT->value,
                'ShipmentReceiptConfirmations',
                (string) $confirmation->id,
                [
                    'branch_id' => $branchId,
                    'tracking_no' => $trackingNo,
                    // Worth recording as null: an unmatched number is the case somebody
                    // will later have to go and reconcile by hand.
                    'shipment_id' => $confirmation->shipment_id,
                    'confirmed_by' => $employeeId,
                ],
            );

            return $confirmation->load('shipment');
        });
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * The shipment a typed tracking number names, or null.
     *
     * `tracking_no` is nullable free text on `shipments` and carries no unique index — a
     * multi-leg transfer can reuse a carrier's number, and so can a clerk who mistypes
     * one. The one addressed TO the confirming branch wins, because that is the leg
     * whose arrival is being asserted; otherwise the most recent, which is the one a
     * number still in circulation belongs to.
     */
    private function resolveByTrackingNo(string $trackingNo, int $branchId): ?Shipment
    {
        return Shipment::where('tracking_no', $trackingNo)
            // Ordered, not filtered: a number matching only another branch's leg still
            // resolves, so the confirmation names the shipment it is about instead of
            // being filed as unmatched for a row that plainly exists.
            ->orderByRaw('CASE WHEN target_branch_id = ? THEN 0 ELSE 1 END', [$branchId])
            ->latest('id')
            ->first();
    }

    /**
     * The carrier's fee, as one expense voucher at the SOURCE branch (spec §2.5).
     *
     * Returns the log id to store on the shipment, or null when there was no fee.
     *
     * Deliberately NOT reversed when a dispatched shipment is later cancelled: the
     * carrier was paid. Unwinding it is the accountant's explicit act through
     * POST /treasury/transactions/{id}/reverse, and it is recorded as an open item.
     *
     * record() refuses a USD amount when no exchange rate is set, and that refusal is
     * left intact on purpose — booking $100 at 1:1 writes 100 SYP-new instead of
     * 1,500,000 with `rate_used` of 1.00, so the receipt reads as self-consistent and the
     * 15,000x error is undetectable afterwards. The whole dispatch fails instead, with
     * the stock movements above rolled back with it, which is the correct outcome: a
     * shipment whose cost cannot be booked has not been dispatched.
     */
    private function bookShippingFee(Shipment $shipment, int $employeeId): ?int
    {
        $fee = (float) $shipment->shipping_fee_usd;

        if ($fee <= 0) {
            return null;
        }

        $log = $this->treasuryService->record((int) $shipment->source_branch_id, $employeeId, [
            'transaction_type' => TreasuryLogType::EXPENSE,
            'category' => TreasuryCategory::SHIPPING->value,
            'title' => 'Shipping fee — '.$shipment->code,
            'description' => 'Carrier fee for shipment '.$shipment->code
                .($shipment->carrier !== null ? ' via '.$shipment->carrier : ''),
            'paid_usd' => $fee,
            'source_type' => 'shipments',
            'source_id' => $shipment->id,
        ]);

        return (int) $log->id;
    }

    /**
     * The stock movements a transition owes, in the shape applyMany() takes.
     *
     * Returned unsorted on purpose. applyMany() imposes the one total lock order the
     * subsystem has; sorting here would create a second one, and two writers with two
     * orders is the deadlock this rule exists to prevent.
     *
     * @return array<int, array{inventory_item_id: int, branch_id: int, delta: int, type: InventoryAdjustmentType, context: array}>
     */
    private function movementsFor(Shipment $shipment, ShipmentStatus $target): array
    {
        [$branchId, $sign, $type, $reason] = match (true) {
            // Dispatch takes the units off the source shelf. applyMany() refuses any line
            // that would drive a shelf below zero, which rolls the whole dispatch back —
            // a shipment cannot leave with stock the branch does not have.
            $target === ShipmentStatus::IN_TRANSIT => [
                (int) $shipment->source_branch_id, -1, InventoryAdjustmentType::SHIPMENT_OUT,
                'Dispatched on shipment '.$shipment->code,
            ],
            // Delivery puts them on the target shelf, creating the stock row at 0 first if
            // that branch has never held the item.
            $target === ShipmentStatus::DELIVERED => [
                (int) $shipment->target_branch_id, 1, InventoryAdjustmentType::SHIPMENT_IN,
                'Received on shipment '.$shipment->code,
            ],
            // Cancelled AFTER dispatch: the units are real and they are not lost because
            // the paperwork was withdrawn, so they go back where they came from. Typed
            // `correction` rather than `shipment_in` — nothing was received anywhere.
            $target === ShipmentStatus::CANCELLED && $shipment->status === ShipmentStatus::IN_TRANSIT => [
                (int) $shipment->source_branch_id, 1, InventoryAdjustmentType::CORRECTION,
                'Shipment '.$shipment->code.' cancelled in transit; stock returned to source',
            ],
            // Cancelled while still pending moves nothing: nothing had left the shelf.
            default => [null, 0, null, null],
        };

        if ($branchId === null) {
            return [];
        }

        return $shipment->items->map(fn (ShipmentItem $line) => [
            'inventory_item_id' => (int) $line->inventory_item_id,
            'branch_id' => $branchId,
            'delta' => $sign * (int) $line->quantity,
            'type' => $type,
            'context' => ['shipment_id' => $shipment->id, 'reason' => $reason],
        ])->all();
    }

    /**
     * Which branch may ask for which transition (spec §2.2): the source dispatches, the
     * target confirms delivery, either may cancel.
     *
     * PENDING is listed as "either side" although it is never a legal destination. It is
     * only ever reached as a backwards attempt, and putting both branches here is what
     * keeps the refusal ORDER right: a caller who owns the shipment gets the ladder's
     * 400, while a third branch still gets 403 and learns nothing about its state. An
     * empty list would answer 403 to the owner too and hide the real reason.
     */
    private function assertBranchMay(Shipment $shipment, ShipmentStatus $target, int $branchId): void
    {
        $source = (int) $shipment->source_branch_id;
        $targetBranch = (int) $shipment->target_branch_id;

        $allowed = match ($target) {
            ShipmentStatus::IN_TRANSIT => [$source],
            ShipmentStatus::DELIVERED => [$targetBranch],
            ShipmentStatus::CANCELLED, ShipmentStatus::PENDING => [$source, $targetBranch],
        };

        if (! in_array($branchId, $allowed, true)) {
            throw AccountantApiException::forbidden(match ($target) {
                ShipmentStatus::IN_TRANSIT => 'Unauthorized. Only the source branch may dispatch this shipment.',
                ShipmentStatus::DELIVERED => 'Unauthorized. Only the target branch may receive this shipment.',
                default => 'Unauthorized. Only a branch on this shipment may change its status.',
            });
        }
    }

    /**
     * The ladder of spec §4.2: pending → in_transit → delivered, with cancelled reachable
     * from the first two. Delivered and cancelled are terminal.
     *
     * A skipped rung is refused as firmly as a backwards one: pending → delivered would
     * put units on the target shelf that were never taken off the source's, which is the
     * one way this subsystem can invent stock out of nothing.
     */
    private function assertLadderAllows(ShipmentStatus $current, ShipmentStatus $target): void
    {
        $allowed = match ($current) {
            ShipmentStatus::PENDING => [ShipmentStatus::IN_TRANSIT, ShipmentStatus::CANCELLED],
            ShipmentStatus::IN_TRANSIT => [ShipmentStatus::DELIVERED, ShipmentStatus::CANCELLED],
            ShipmentStatus::DELIVERED, ShipmentStatus::CANCELLED => [],
        };

        if (! in_array($target, $allowed, true)) {
            // 400, not 409: there is no state the caller could wait for and retry from —
            // the move does not exist on the ladder at all. The contract pins the code.
            //
            // Which of the two messages depends on what the caller actually attempted:
            // the contract's string says "you cannot go *back*", which is a lie if they
            // tried to skip a rung forwards.
            $from = self::LADDER[$current->value] ?? null;
            $to = self::LADDER[$target->value] ?? null;
            $isBackwards = $from !== null && $to !== null && $to < $from;

            throw AccountantApiException::badRequest(
                $isBackwards ? self::BACKWARDS_TRANSITION_MESSAGE : self::OFF_LADDER_MESSAGE
            );
        }
    }

    /**
     * Where the stock is going. Existence is checked here rather than trusted from the
     * FormRequest because the service is also called directly, and a target that does not
     * exist would fail on the FK with a 500 instead of a readable 422.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveTargetBranch(array $data, int $sourceBranchId): Branch
    {
        $target = Branch::find((int) ($data['targetBranchId'] ?? 0));

        if (! $target) {
            throw ValidationException::withMessages([
                'targetBranchId' => 'The branch this shipment is going to does not exist.',
            ]);
        }

        if ((int) $target->id === $sourceBranchId) {
            // Allowed through, it would decrement and then increment the same shelf and
            // leave two adjustments explaining a movement that never happened.
            throw ValidationException::withMessages([
                'targetBranchId' => 'A branch cannot ship to itself.',
            ]);
        }

        return $target;
    }

    /**
     * The body's `items[]` turned into insertable lines, each carrying the catalogue cost
     * frozen at this moment.
     *
     * @param  array<int, array{itemId?: int|string, quantity?: int}>  $items
     * @return Collection<int, array{inventory_item_id: int, title: string, quantity: int, unit_cost_usd: float}>
     */
    private function resolveLines(array $items): Collection
    {
        $lines = collect();

        foreach ($items as $line) {
            // One definition, on the model: the two services deliberately do not depend
            // on each other (spec §5), so a private copy in each is how this drifts.
            $item = InventoryItem::resolve($line['itemId'] ?? '', 'items');

            // shipment_items carries unique(shipment_id, inventory_item_id), so a body
            // naming the same item twice would abort the insert with an integrity error —
            // a 500 for what is plainly a client mistake. Refused here, in the language
            // the caller sent: "two lines" is a question only they can answer, and
            // silently summing them would return a shipment they did not write.
            if ($lines->has($item->id)) {
                throw ValidationException::withMessages([
                    'items' => 'Item "'.$item->code.'" appears on more than one line. Send it once, with the total quantity.',
                ]);
            }

            $lines->put($item->id, [
                'inventory_item_id' => (int) $item->id,
                'title' => (string) $item->title,
                'quantity' => (int) ($line['quantity'] ?? 0),
                // Nullable in the catalogue; shipment_items.unit_cost_usd is not.
                'unit_cost_usd' => (float) ($item->unit_cost_usd ?? 0),
            ]);
        }

        return $lines->values();
    }

    /**
     * A human line for `items_summary` when the body sent none. The contract shows this
     * column as free text on the shipping board, and "3 items" is what a dispatcher reads
     * off a manifest.
     *
     * @param  Collection<int, array{title: string, quantity: int}>  $lines
     */
    private function summarise(Collection $lines): ?string
    {
        if ($lines->isEmpty()) {
            return null;
        }

        return $lines->map(fn (array $line) => $line['title'].' x'.$line['quantity'])->implode('، ');
    }

    /**
     * Derived from the two branches' `is_main_warehouse` flags, never accepted from the
     * client (spec §3.5) — a caller who could label a branch_to_branch move
     * main_to_branch would put every warehouse report permanently out of step with stock.
     */
    private function transferType(int $sourceBranchId, int $targetBranchId): ShipmentTransferType
    {
        $main = Branch::whereIn('id', [$sourceBranchId, $targetBranchId])
            ->where('is_main_warehouse', true)
            ->pluck('id');

        return match (true) {
            $main->contains($sourceBranchId) => ShipmentTransferType::MAIN_TO_BRANCH,
            $main->contains($targetBranchId) => ShipmentTransferType::BRANCH_TO_MAIN,
            default => ShipmentTransferType::BRANCH_TO_BRANCH,
        };
    }

    /**
     * The relations ShipmentResource reads, loaded in one go rather than one query per
     * key. withTrashed() on the catalogue side so a line for an item retired since the
     * shipment was raised still shows what it was.
     */
    private function withContext(Shipment $shipment): Shipment
    {
        return $shipment->load([
            'sourceBranch',
            'targetBranch',
            'items.item' => fn ($query) => $query->withTrashed(),
        ]);
    }
}
