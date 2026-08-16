<?php

namespace App\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\InventoryAdjustmentType;
use App\Enums\InventoryTxType;
use App\Enums\RecipientCategory;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Enums\SupplyRequestStatus;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\InventoryServiceInterface;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\InventoryItem;
use App\Models\InventoryOperation;
use App\Models\InventoryPhysicalCount;
use App\Models\InventoryStock;
use App\Models\InventorySupplyRequest;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Student;
use App\Models\StudentDeliverable;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * The stock reads, the supply-request workflow, adjustments, reconciliation and student
 * claims. Shipments live in ShipmentService; the two share InventoryMovementService,
 * which is the only thing in the codebase allowed to write inventory_stocks.quantity.
 *
 * The whole interface is implemented as of Task 7: the two reads, the four supply-request
 * routes, the adjustment and reconciliation pair, and the student claim. The signatures
 * were frozen in Task 3 — see the interface for why.
 */
class InventoryService implements InventoryServiceInterface
{
    /**
     * The contract's 409 body, verbatim from the `خطأ - الطلب معتمد مسبقاً` example on
     * `PUT /inventory/requests/:id`: "the request cannot be edited after it is approved".
     *
     * One string for all three guarded operations — edit, cancel and action are refused
     * for exactly the same reason, and the contract only illustrates the edit case. The
     * project convention is that the Postman example is authoritative even where it reads
     * narrower than the code path it covers.
     */
    private const NOT_PENDING_MESSAGE = 'لا يمكن تعديل الطلب بعد اعتماده';

    /**
     * The only three movement types a request body may name (spec §3.7, and the comment on
     * the enum). The other five are written by the machinery that owns them: a caller who
     * could send `shipment_out` would forge a dispatch no shipment ever made, and
     * `reconciliation` without a count row behind it is a discrepancy with no evidence.
     */
    private const CLIENT_ADJUSTMENT_TYPES = [
        InventoryAdjustmentType::DAMAGE,
        InventoryAdjustmentType::LOSS,
        InventoryAdjustmentType::CORRECTION,
    ];

    /**
     * The contract's 403 body on the claim endpoint, verbatim: "the student is blocked
     * because of financial arrears". One of the three Arabic strings the CDC pins.
     */
    private const ARREARS_MESSAGE = 'الطالب محظور بسبب متأخرات مالية';

    /**
     * The contract's 409 body on the dispense endpoint, verbatim: "the requested quantity
     * is not available in this branch's stock".
     *
     * 409 and not the 422 InventoryMovementService raises for the same shortfall: the
     * body is well-formed and the caller is allowed to do this — the shelf is simply
     * empty, which is a state that changes when the next shipment lands. That is what a
     * caller retries on, and it is what 409 means.
     */
    private const INSUFFICIENT_STOCK_MESSAGE = 'الكمية المطلوبة غير متوفرة في مخزون الفرع';

    /**
     * How long a loan runs when the body does not say.
     *
     * NOT from the contract — no Phase 2 Postman collection is in the repo, and nothing
     * in the schema or the config carries a loan period. A returnable item has to get a
     * due date from somewhere: `due_back_at` is what turns a claim into a loan anyone can
     * chase, and leaving it null on a returnable item would make every loan open-ended
     * while still counting under activeLoansCount. Thirty days is a placeholder the body
     * can override with `dueBackAt`; recorded as an open item.
     */
    private const DEFAULT_LOAN_DAYS = 30;

    public function __construct(
        private readonly InventoryMovementService $movements,
        private readonly StudentFinanceServiceInterface $studentFinance,
        // Task 2's dispense takes money at the counter, and every leg of it goes through
        // record() (spec §2.3) — it owns the exchange-rate guard, the negative-amount
        // guard, the drawer lock and the audit line. Defaulted, like the two below, so
        // the hand-built instances in the unit tests keep working unchanged; the
        // container still resolves the interface, which reaches the full
        // Logged(Cached(TreasuryService)) pipeline the rest of the API sees.
        private readonly TreasuryServiceInterface $treasuryService = new TreasuryService(new ExchangeRateService),
        // Defaulted to the class the container injects anyway, so the hand-built
        // instances in the unit tests keep working unchanged; a class-typed parameter is
        // still resolved through make() when the binding builds this service.
        private readonly AuditLogger $audit = new AuditLogger,
        // Same treatment, same reason. Only claimDeliverable() uses it: the other write
        // paths here move stock through InventoryMovementService, which raises its own
        // `low_stock` line.
        private readonly StaffNotifier $notifier = new StaffNotifier,
    ) {}

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function mainStock(): array
    {
        // Branch does not use BelongsToBranch, so this genuinely searches every branch —
        // which is the point: the caller is usually sitting at a different one.
        $main = Branch::where('is_main_warehouse', true)->first();

        if (! $main) {
            // Same treatment TreasuryService::record() gives a missing exchange rate: an
            // install that has not been configured is reported as a 422 the caller can
            // read, not a 500 whose message production swallows. Nothing in the API can
            // set this flag, so the fix is a seeder run, not a retry.
            throw ValidationException::withMessages([
                'branch' => 'No branch is flagged as the main warehouse. Inventory cannot be reported until one is.',
            ]);
        }

        $items = $this->stockRows($main->id);

        // A datetime column compared against dates loses everything after 00:00:00 on the
        // closing day — four separate Phase 1 numbers were quietly short by a day of
        // takings. endOfMonth() carries 23:59:59.999999, so the last shipment of the month
        // is inside the window.
        $start = now()->startOfMonth();
        $end = now()->endOfMonth();

        return [
            'stats' => [
                // Derived from the same rows the response lists, not from a second
                // SUM() query. Two numbers computed two ways are two numbers that can
                // disagree, and the list is the one the accountant is looking at.
                'total_main_stock' => (int) $items->sum('quantity'),
                'dispatched_to_branches_this_month' => (int) ShipmentItem::query()
                    // whereHas, not a join: shipments soft-deletes, and the relation
                    // applies that filter for us. A raw join would silently count the
                    // lines of a withdrawn shipment.
                    ->whereHas('shipment', fn ($query) => $query
                        ->where('source_branch_id', $main->id)
                        ->whereNotNull('dispatched_at')
                        ->where('dispatched_at', '>=', $start)
                        ->where('dispatched_at', '<=', $end))
                    ->sum('quantity'),
                'pending_branch_requests' => InventorySupplyRequest::query()
                    ->where('source_branch_id', $main->id)
                    ->where('status', SupplyRequestStatus::PENDING->value)
                    ->count(),
                // Spec §4.1 defines this as `quantity <= min_quantity`, which also counts
                // a shelf that has hit zero. Deliberate: an empty shelf is the loudest
                // possible restock alert, and this is the alert count, not the
                // InventoryStock::status bucket (which reports zero as out_of_stock).
                'low_stock_alerts' => $items
                    ->filter(fn (InventoryStock $stock) => $stock->quantity <= $stock->min_quantity)
                    ->count(),
            ],
            'items' => $items,
        ];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function branchStock(int $branchId): array
    {
        // Existence only — there is deliberately no ownership check. Reads are
        // cross-branch by design (spec §2.2); it is the writes that are fenced.
        // findOrFail keeps an unknown branch a 404 instead of an empty, plausible page of
        // zeros that reads as "this branch holds nothing".
        $branch = Branch::findOrFail($branchId);

        $items = $this->stockRows($branch->id);

        return [
            'stats' => [
                'total_items' => (int) $items->sum('quantity'),
                // Strictly above zero: an empty shelf is counted once, under
                // out_of_stock_count, not twice. This matches InventoryStock::status,
                // which tests quantity <= 0 first.
                'low_stock_count' => $items
                    ->filter(fn (InventoryStock $stock) => $stock->quantity > 0
                        && $stock->quantity <= $stock->min_quantity)
                    ->count(),
                'out_of_stock_count' => $items
                    ->filter(fn (InventoryStock $stock) => $stock->quantity <= 0)
                    ->count(),
                // Real, not stubbed (spec §2.8): a loan is an unreturned claim of a
                // returnable item. withTrashed() on the catalogue side so retiring an
                // item does not make the copies students are still holding disappear
                // from the count.
                'active_loans_count' => StudentDeliverable::query()
                    ->where('branch_id', $branch->id)
                    ->whereNull('returned_at')
                    ->whereHas('item', fn ($query) => $query->withTrashed()->where('is_returnable', true))
                    ->count(),
            ],
            'items' => $items,
        ];
    }

    // ---- Task 4: supply requests -------------------------------------------------------

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function createRequest(array $data, int $branchId, int $employeeId): InventorySupplyRequest
    {
        // Spec §2.2: you request stock FOR yourself. A request aimed at somebody else's
        // branch would have that branch receiving units it never asked for, and its own
        // accountant — the only one allowed to edit or cancel it — could do neither.
        if ((int) ($data['targetBranchId'] ?? 0) !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only request stock for your own branch.'
            );
        }

        $item = $this->resolveRequestedItem($data);
        $source = $this->resolveSourceBranch($data, $branchId);

        return DB::transaction(function () use ($data, $branchId, $employeeId, $item, $source) {
            $supplyRequest = InventorySupplyRequest::create([
                // `code` is unique and NOT NULL, but the contract's value is derived from
                // the row id, which does not exist until the insert has run. The
                // placeholder is rewritten two lines down and, because both writes are in
                // one transaction, is never visible to anyone.
                'code' => 'REQ-'.Str::uuid(),
                'inventory_item_id' => $item->id,
                // The typed text rather than the catalogue title: the audit trail should
                // show what was asked for even when the match was approximate.
                'item_title' => $data['itemTitle'] ?? $item->title,
                'source_branch_id' => $source->id,
                'target_branch_id' => $branchId,
                'requested_qty' => (int) $data['requestedQty'],
                'status' => SupplyRequestStatus::PENDING->value,
                'reason' => $data['reason'] ?? null,
                'requested_by' => $employeeId,
            ]);

            $supplyRequest->update(['code' => 'REQ-'.$supplyRequest->id]);

            return $this->withContext($supplyRequest);
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function updateRequest(int $id, array $data, int $branchId): InventorySupplyRequest
    {
        $supplyRequest = $this->pendingRequestFor(
            $id, $branchId, 'target_branch_id',
            'Unauthorized. Only the branch that raised this request may edit it.'
        );

        $changes = [];

        if (isset($data['itemId']) || isset($data['itemTitle'])) {
            $item = $this->resolveRequestedItem($data);
            $changes['inventory_item_id'] = $item->id;
            $changes['item_title'] = $data['itemTitle'] ?? $item->title;
        }

        if (isset($data['requestedQty'])) {
            $changes['requested_qty'] = (int) $data['requestedQty'];
        }

        // array_key_exists, not isset: clearing the reason is an edit like any other.
        if (array_key_exists('reason', $data)) {
            $changes['reason'] = $data['reason'];
        }

        $supplyRequest->update($changes);

        return $this->withContext($supplyRequest);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function cancelRequest(int $id, int $branchId): InventorySupplyRequest
    {
        $supplyRequest = $this->pendingRequestFor(
            $id, $branchId, 'target_branch_id',
            'Unauthorized. Only the branch that raised this request may cancel it.'
        );

        // Both writes or neither. A row soft-deleted while still reading `pending` would
        // come back as a live pending request nobody intends to fulfil the moment anyone
        // restored it.
        return DB::transaction(function () use ($supplyRequest) {
            $supplyRequest->update(['status' => SupplyRequestStatus::CANCELLED->value]);
            $supplyRequest->delete();

            return $this->withContext($supplyRequest);
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function actionRequest(int $id, array $data, int $branchId, int $employeeId): InventorySupplyRequest
    {
        $supplyRequest = $this->pendingRequestFor(
            $id, $branchId, 'source_branch_id',
            'Unauthorized. Only the branch asked to fulfil this request may action it.'
        );

        $approving = ($data['action'] ?? null) === 'approve';

        // The approval and the shipment it generates are one fact (spec §4.3). Written
        // apart, a failure between them leaves either a request marked approved that
        // nothing will ever ship, or a shipment nobody authorised. Note that a MISSING
        // wrapper here would still pass every test — RefreshDatabase already holds a
        // transaction — so this is written from the call site, not from a red test.
        return DB::transaction(function () use ($supplyRequest, $data, $employeeId, $approving) {
            if (! $approving) {
                $supplyRequest->update([
                    'status' => SupplyRequestStatus::REJECTED->value,
                    'rejection_reason' => $data['rejectionReason'],
                    'actioned_by' => $employeeId,
                    'actioned_at' => now(),
                ]);

                return $this->withContext($supplyRequest);
            }

            // The fulfiller may send fewer than were asked for; sending exactly what was
            // asked for is the common case and needs no key in the body.
            $approvedQty = (int) ($data['approvedQty'] ?? $supplyRequest->requested_qty);

            $supplyRequest->update([
                'status' => SupplyRequestStatus::APPROVED->value,
                'approved_qty' => $approvedQty,
                'actioned_by' => $employeeId,
                'actioned_at' => now(),
            ]);

            // Hand the resource the shipment that was just created instead of letting it
            // lazy-load one: `shipmentId` is the half of this response the caller acts on.
            $supplyRequest->setRelation(
                'shipment',
                $this->openShipmentFor($supplyRequest, $approvedQty, $employeeId)
            );

            return $this->withContext($supplyRequest);
        });
    }

    // ---- Task 6: adjustments & reconciliation ------------------------------------------

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function adjust(array $data, int $branchId, int $employeeId): InventoryAdjustment
    {
        // Spec §2.2: you write off YOUR shelf. Adjusting another branch's stock is
        // indistinguishable from stealing from it — the units disappear and the ledger
        // says the loss was theirs.
        if ((int) ($data['branchId'] ?? 0) !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only adjust stock at your own branch.'
            );
        }

        $item = InventoryItem::resolve($data['itemId'] ?? '');
        $type = $this->clientAdjustmentType($data['type'] ?? '');

        // One movement, but still an explicit transaction: apply() writes the ledger row
        // and the running total as two statements and refuses to run without one. Note
        // that a MISSING wrapper here would pass every test — RefreshDatabase already
        // holds a transaction, so the guard inside apply() is inert under test.
        // The arrow function became a block for one reason: the audit line belongs
        // INSIDE this transaction, at the end, so a write-off that rolls back leaves no
        // line claiming the shelf moved. Nothing else about the call changed.
        $adjustment = DB::transaction(function () use ($item, $branchId, $data, $type, $employeeId) {
            $adjustment = $this->movements->apply(
                (int) $item->id,
                $branchId,
                (int) ($data['quantityChange'] ?? 0),
                $type,
                $employeeId,
                ['reason' => $data['reason'] ?? null],
            );

            $this->audit->record(
                AuditAction::ADJUST_INVENTORY->value,
                'InventoryAdjustments',
                (string) $adjustment->id,
                [
                    'branch_id' => $branchId,
                    'inventory_item_id' => (int) $item->id,
                    'quantity_change' => (int) ($data['quantityChange'] ?? 0),
                    'type' => $type->value,
                    'reason' => $data['reason'] ?? null,
                ],
            );

            return $adjustment;
        });

        // For the resource's item_code / item_title. withTrashed() so writing off the last
        // copies of a retired catalogue entry still names what was written off.
        return $adjustment->load(['item' => fn ($query) => $query->withTrashed()]);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function reconciliation(int $branchId): Collection
    {
        return InventoryPhysicalCount::query()
            ->with(['item' => fn ($query) => $query->withTrashed()])
            ->where('branch_id', $branchId)
            // The open counts, and only those: a settled one is history, and listing it
            // would put a discrepancy back in front of the accountant who has already
            // dealt with it (spec §2.7).
            ->whereNull('applied_at')
            ->orderBy('inventory_item_id')
            ->get();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function applyReconciliation(array $data, int $branchId, int $employeeId): int
    {
        if ((int) ($data['branchId'] ?? 0) !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only reconcile stock at your own branch.'
            );
        }

        $counted = $this->resolveCountedLines($data['items'] ?? []);

        // Default TRUE (spec §2.7): the contract's body never sends this key and its
        // success example reports an item that was adjusted, so the default path is
        // byte-identical to the contract. `false` is the documented superset that records
        // a count and leaves it open — the only thing that gives GET anything to return.
        $apply = (bool) ($data['apply'] ?? true);

        // The counts, the movements they justify and the stamp that closes them are one
        // fact. Written apart, a failure between them leaves either a shelf moved by a
        // count that was never recorded, or an open count whose adjustment already ran and
        // which the next call would apply a second time. A missing wrapper would still
        // pass every test — RefreshDatabase holds a transaction of its own — so this is
        // written from the call site, not from a red test.
        return DB::transaction(function () use ($counted, $branchId, $employeeId, $apply) {
            // ---- CANONICAL LOCK ORDER: stock -> shipment -> treasury ------------------
            // Stock first, and taken by InventoryMovementService, which owns the order
            // within it (spec §2.4). These are the same rows applyMany() takes below, so
            // they are already held by the time it re-reads them. Taken even when nothing
            // will move: `apply: false` still records a snapshot, and a snapshot worth
            // keeping is one that was really on the shelf at a single instant.
            $live = $this->movements->lockedQuantities($branchId, $counted->keys()->all());

            $movements = [];
            $appliedAt = now();

            foreach ($counted as $itemId => $countedQty) {
                // A shelf the branch has never stocked reads 0 — and a count of it is
                // exactly how that row comes into existence.
                $systemQty = $live[$itemId] ?? 0;

                // Upsert, not insert: an item counted twice before anyone settles it has
                // one open discrepancy, not two, and the newer count is the true one. The
                // applied rows are left alone — they are the audit trail.
                $count = InventoryPhysicalCount::firstOrNew([
                    'branch_id' => $branchId,
                    'inventory_item_id' => $itemId,
                    'applied_at' => null,
                ]);

                $count->fill([
                    // Snapshotted (spec §3.8) so the discrepancy still reads as what the
                    // counter saw after later movements. It is deliberately NOT what the
                    // adjustment below is computed from.
                    'system_qty' => $systemQty,
                    'counted_qty' => $countedQty,
                    'counted_by' => $employeeId,
                ]);

                if ($apply) {
                    $count->applied_at = $appliedAt;
                    $count->applied_by = $employeeId;
                }

                $count->save();

                // THE difference: counted against LIVE stock read under the lock a few
                // lines up, never against $count->system_qty. They are equal on this call
                // and stop being equal the moment a count is recorded now and settled
                // later — and the stale one would write a delta that lands the shelf
                // somewhere nobody counted.
                $difference = $countedQty - $systemQty;

                if (! $apply || $difference === 0) {
                    continue;
                }

                $movements[] = [
                    'inventory_item_id' => $itemId,
                    'branch_id' => $branchId,
                    'delta' => $difference,
                    'type' => InventoryAdjustmentType::RECONCILIATION,
                    'context' => ['reason' => 'Physical count #'.$count->id.': counted '
                        .$countedQty.' against '.$systemQty.' on the system'],
                ];
            }

            if ($movements !== []) {
                // Unsorted on purpose: applyMany() imposes the one total order there is.
                $this->movements->applyMany($movements, $employeeId);
            }

            // No single row to name: a reconciliation is a branch-wide count, so the
            // entity is the branch and the shape of the count is in the metadata.
            $this->audit->record(
                AuditAction::APPLY_RECONCILIATION->value,
                'InventoryPhysicalCounts',
                (string) $branchId,
                [
                    'branch_id' => $branchId,
                    'counted_items' => $counted->count(),
                    'adjusted_items' => count($movements),
                    'applied' => $apply,
                ],
            );

            // How many items were really adjusted, which is what the contract's
            // `adjustedItemsCount` reports — a shelf that already agreed with the count is
            // not one of them, and with `apply: false` none of them are.
            return count($movements);
        });
    }

    // ---- Task 7: student deliverables --------------------------------------------------

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function claimDeliverable(int $studentId, array $data, int $branchId, int $employeeId): StudentDeliverable
    {
        // 1. Branch (spec §2.2). Handing out another branch's stock takes units off a
        //    shelf nobody at that location agreed to empty, and the claim row would name
        //    them as the ones who did it.
        if ((int) ($data['branchId'] ?? 0) !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only hand out stock at your own branch.'
            );
        }

        // 2. The student. `students` has no branch_id and no BelongsToBranch, so this is
        //    institute-wide on purpose — the branch question is the arrears gate's, which
        //    reads through student_course and therefore only sees this branch.
        $student = Student::findOrFail($studentId);

        // 3. THE GATE (spec §2.9). Asked of StudentFinanceService, never re-derived here.
        //    `total_price - paid` is the tempting version and it is wrong: since fines
        //    became their own receivable, that expression is the COURSE FEE alone, and
        //    Phase 1 shipped it — a student whose fee was settled and whose fine was not
        //    walked up and collected a certificate. outstandingFor() is the one entry
        //    point to REMAINING_SQL, which counts both.
        //
        //    Before the item is resolved, so a blocked student is told they are blocked
        //    rather than that their item id was mistyped.
        $outstanding = $this->studentFinance->outstandingFor((int) $student->id);

        if ($outstanding > 0) {
            // The staff feed's `unpaid_student` line (spec §2.4), written HERE rather
            // than after a transaction — because this path has none. The gate refuses
            // before anything is opened, so there is no commit to defer to and
            // DB::afterCommit() would only fire immediately while implying a transaction
            // the next reader would go looking for. The insert lands on its own and
            // survives the throw two lines down, which is the point: the refusal is the
            // event, and it is the one nobody at the counter writes down.
            //
            // Position is load-bearing. It sits AFTER the branch check and the student
            // lookup and BEFORE the item is resolved, so the only claim it reports is one
            // refused for arrears — a foreign branch (403), an unknown student (404) and
            // an empty shelf (422) each leave the feed alone, as they should: none of
            // them is a statement about the student's balance.
            $this->notifier->unpaidStudent($student, $branchId, (float) $outstanding);

            throw AccountantApiException::forbidden(self::ARREARS_MESSAGE);
        }

        $item = InventoryItem::resolve($data['itemId'] ?? '');
        $quantity = max(1, (int) ($data['quantity'] ?? 1));

        // 4. The movement and the handover are one fact. Written apart, a failure between
        //    them leaves either stock off the shelf with no record of who took it, or a
        //    claim row asserting a handover the shelf never paid for. A MISSING wrapper
        //    would pass every test — RefreshDatabase already holds a transaction, so the
        //    guard inside apply() is inert under test — so this is written from the call
        //    site, not from a red test.
        $deliverable = DB::transaction(function () use ($student, $item, $quantity, $branchId, $employeeId, $data) {
            // Negative: a claim takes units out. apply() takes the stock row under lock
            // and refuses to go past zero, so two accountants cannot both hand over the
            // last copy — the second one's whole transaction rolls back, this row
            // included.
            $adjustment = $this->movements->apply(
                (int) $item->id,
                $branchId,
                -$quantity,
                InventoryAdjustmentType::STUDENT_CLAIM,
                $employeeId,
                [
                    'student_id' => (int) $student->id,
                    'reason' => 'Claimed by student #'.$student->id
                        .($item->is_returnable ? ' (on loan)' : ''),
                ],
            );

            $deliverable = StudentDeliverable::create([
                'student_id' => $student->id,
                'inventory_item_id' => $item->id,
                'branch_id' => $branchId,
                'quantity' => $quantity,
                // Coalesced: inventory_items.unit_price_usd is NULLABLE — two of the ten
                // seeded items have no price — while this column is NOT NULL. Frozen
                // here so a later catalogue edit cannot restate what was handed over,
                // the same reason shipment_items freezes unit_cost_usd.
                'unit_price_usd' => (float) ($item->unit_price_usd ?? 0),
                'claimed_at' => now(),
                // Only when the item comes back (spec §2.8). A certificate has no due
                // date, and stamping one would put it in activeLoansCount's company as a
                // loan that can never be returned.
                'due_back_at' => $item->is_returnable
                    ? $this->dueBackAt($data['dueBackAt'] ?? null)
                    : null,
                'delivered_by' => $employeeId,
                // The ledger row this handover caused, so the movement and the reason for
                // it are navigable in both directions.
                'inventory_adjustment_id' => $adjustment->id,
            ]);

            $this->audit->record(
                AuditAction::CLAIM_DELIVERABLE->value,
                'StudentDeliverables',
                (string) $deliverable->id,
                [
                    'student_id' => (int) $student->id,
                    'inventory_item_id' => (int) $item->id,
                    'quantity' => $quantity,
                    'branch_id' => $branchId,
                ],
            );

            // Set, not re-queried: the resource reads remaining_stock off the adjustment,
            // and re-reading inventory_stocks would report a quantity a later movement had
            // already changed rather than the result of this call.
            return $deliverable->setRelation('adjustment', $adjustment);
        });

        // withTrashed() so handing over the last copies of a retired catalogue entry still
        // names what was handed over.
        return $deliverable->load([
            'item' => fn ($query) => $query->withTrashed(),
            'student.user',
        ]);
    }

    // ---- Phase 4 Task 2: stock intake, dispensing and the operations log ----------------

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function addStockItem(array $data, int $branchId, int $employeeId): InventoryStock
    {
        // The location, and the branch rule that goes with it, before anything is
        // resolved or written: a foreign branch must leave with nothing on any table
        // (spec §4.1). `branchId` reaches here from the URL — the FormRequest overwrites
        // whatever the body said — so `POST /inventory/main/items`, which has no such
        // segment, arrives with null and means the warehouse.
        $location = $this->stockingLocation($data, $branchId);

        $stock = DB::transaction(function () use ($data, $location, $employeeId) {
            $item = $this->catalogueRowFor($data);

            // firstOrCreate, not apply(): the row has to exist even when the opening
            // quantity is zero — a branch that stocks an item and has none of it yet is
            // a real state, and it is the row the first delivery increments. This writes
            // the row, never the quantity, which is the invariant
            // InventoryMovementService owns.
            $stock = InventoryStock::firstOrCreate(
                ['inventory_item_id' => $item->id, 'branch_id' => $location],
                ['quantity' => 0, 'min_quantity' => (int) ($data['minQuantity'] ?? 0)]
            );

            // An existing shelf keeps its own reorder point unless the body restates it.
            if (! $stock->wasRecentlyCreated && array_key_exists('minQuantity', $data)) {
                $stock->update(['min_quantity' => (int) $data['minQuantity']]);
            }

            $opening = (int) ($data['quantity'] ?? 0);

            if ($opening > 0) {
                // A `correction`, and through the movement service like everything else.
                // Writing inventory_stocks.quantity here instead would leave a shelf
                // holding 40 units with nothing in the ledger saying where they came
                // from — unattributable stock is exactly what Phase 2 §2.3 forbids.
                $adjustment = $this->movements->apply(
                    (int) $item->id,
                    $location,
                    $opening,
                    InventoryAdjustmentType::CORRECTION,
                    $employeeId,
                    ['reason' => 'Opening stock for "'.$item->title.'" at branch #'.$location],
                );

                // From the movement rather than a re-read: the two are written in the
                // same transaction, and re-reading would report whatever a later
                // movement had already done instead of the result of this call.
                $stock->quantity = (int) $adjustment->quantity_after;
            }

            return $stock->setRelation('item', $item);
        });

        // No audit line: AuditAction has no case for stocking a shelf (spec §4.3 lists
        // the nine this phase adds and this is not one of them), and the movement itself
        // is already in inventory_adjustments with the employee who made it.
        return $stock;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function dispense(array $data, int $branchId, int $employeeId): InventoryOperation
    {
        // 1. Branch, first and before every other refusal (spec §4.1). Handing out
        //    another branch's stock empties a shelf nobody at that location agreed to
        //    empty, and the operations log would name them as the ones who did it.
        if ((int) ($data['branchId'] ?? 0) !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only dispense stock at your own branch.'
            );
        }

        // 2. The cancelled currency (spec §2.2). Accepted as a key and refused as a
        //    value: three phases of schema carry two legs, and silently dropping money a
        //    cashier says they took is the worst failure this surface has.
        $this->refuseCancelledCurrency($data);

        $item = InventoryItem::resolve($data['itemId'] ?? '');
        $txType = $this->dispenseTxType($data['txType'] ?? '');
        $category = $this->recipientCategory($data['recipientCategory'] ?? '');
        $quantity = max(1, (int) ($data['quantity'] ?? 1));

        $usd = (float) ($data['amountUSD'] ?? 0);
        $sypNew = (float) ($data['amountSypNew'] ?? 0);

        // 3. Only a sale carries money. An `issue` is a teacher collecting classroom
        //    materials and a `return` is stock coming back; booking a receipt against
        //    either would put cash in the drawer that the counter never took.
        if ($txType !== InventoryTxType::SALE && ($usd > 0 || $sypNew > 0)) {
            throw ValidationException::withMessages([
                'txType' => 'Only a sale may carry a payment. An issue hands stock over free and a return brings it back.',
            ]);
        }

        // 4. The student behind the typed academic id, when there is one. Resolved
        //    before the transaction because it is a read the write does not depend on,
        //    and NOT required: a teacher has no student_code, and an id that matches
        //    nothing is still stored as typed (spec §3.2) rather than dropped.
        $student = $this->studentBehind($data['academicId'] ?? null, $category);

        $operation = DB::transaction(function () use (
            $data, $item, $txType, $category, $quantity, $usd, $sypNew, $student, $branchId, $employeeId
        ) {
            // ---- CANONICAL LOCK ORDER: stock -> treasury --------------------------
            // Stock first and taken by InventoryMovementService, which owns the order
            // within it (spec §2.4). This is the same row apply() takes below, so it is
            // already held by the time that runs.
            $onTheShelf = $this->movements->lockedQuantities($branchId, [(int) $item->id])[(int) $item->id] ?? 0;

            // The contract's 409, and it has to be raised HERE: apply() refuses the same
            // movement with a 422 whose message is English and whose meaning is "the
            // request was malformed", when in fact the request was fine and the shelf is
            // empty. A return adds stock and can never fail this way.
            if ($txType !== InventoryTxType::RETURN && $onTheShelf < $quantity) {
                throw AccountantApiException::conflict(self::INSUFFICIENT_STOCK_MESSAGE);
            }

            // Direction is derived from the type, never accepted from the client: a
            // caller who could send a positive delta on a sale would invent stock and
            // take payment for it in the same request.
            $delta = $txType === InventoryTxType::RETURN ? $quantity : -$quantity;

            $adjustment = $this->movements->apply(
                (int) $item->id,
                $branchId,
                $delta,
                // DISPENSE, not STUDENT_CLAIM: the recipient here may be a teacher or an
                // administrator, and typing those as a student claim puts a student's name
                // on a row that never involved one — and misstates any report grouping by
                // movement type. Phase 2's claim endpoint keeps STUDENT_CLAIM.
                $txType === InventoryTxType::RETURN
                    ? InventoryAdjustmentType::DISPENSE_RETURN
                    : InventoryAdjustmentType::DISPENSE,
                $employeeId,
                [
                    // Null for a teacher or an administrator, which is what the column
                    // is nullable for.
                    'student_id' => $student?->id,
                    'reason' => 'Dispensed to '.$data['recipientName'].' ('.$category->value.')',
                ],
            );

            $operation = InventoryOperation::create([
                // `code` is unique and NOT NULL but the contract's value is derived from
                // the row id, which does not exist until the insert has run. Rewritten
                // below inside this same transaction, so the placeholder is never
                // visible to anyone — the same treatment REQ- and SHP- get.
                'code' => 'OP-'.Str::uuid(),
                'branch_id' => $branchId,
                'inventory_item_id' => $item->id,
                'inventory_adjustment_id' => $adjustment->id,
                'quantity' => $quantity,
                'tx_type' => $txType->value,
                'recipient_category' => $category->value,
                'recipient_name' => $data['recipientName'],
                // Stored as typed whether or not it resolved.
                'academic_id' => $data['academicId'] ?? null,
                'student_id' => $student?->id,
                'amount_usd' => $usd,
                'amount_syp_new' => $sypNew,
                'performed_by' => $employeeId,
            ]);

            $operation->update(['code' => 'OP-'.$operation->id]);

            if ($usd > 0 || $sypNew > 0) {
                // Through record(), never into main_treasury_logs (spec §2.3): it holds
                // the exchange-rate guard, the negative-amount guard and the drawer
                // lock. A USD leg with no rate set throws out of here and rolls the
                // movement above back with it, which is the correct outcome — stock that
                // left the shelf against a payment that could not be booked is worse
                // than a refused sale.
                $log = $this->treasuryService->record($branchId, $employeeId, [
                    'transaction_type' => TreasuryLogType::INCOME,
                    'category' => TreasuryCategory::INVENTORY_SALE->value,
                    'title' => 'Inventory sale — '.$operation->code,
                    'description' => $quantity.' x '.$item->title.' to '.$data['recipientName'],
                    'paid_usd' => $usd,
                    'paid_syp_new' => $sypNew,
                    'source_type' => 'inventory_operations',
                    'source_id' => $operation->id,
                    // Feeds usd_banknote_serials, and only when the recipient really is
                    // a student — the column is a FK.
                    'student_id' => $student?->id,
                ]);

                $operation->update(['treasury_log_id' => $log->id]);
            }

            $this->audit->record(
                AuditAction::DISPENSE_INVENTORY->value,
                'InventoryOperations',
                (string) $operation->id,
                [
                    'branch_id' => $branchId,
                    'inventory_item_id' => (int) $item->id,
                    'quantity' => $quantity,
                    'tx_type' => $txType->value,
                    'recipient_category' => $category->value,
                    'treasury_log_id' => $operation->treasury_log_id,
                ],
            );

            // Set, not re-queried, for the resource's remaining_stock — the same reason
            // claimDeliverable() hands its adjustment over.
            return $operation->setRelation('adjustment', $adjustment);
        });

        // withTrashed() so dispensing the last copies of a retired catalogue entry still
        // names what went over the counter.
        return $operation->load(['item' => fn ($query) => $query->withTrashed()]);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function operations(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = InventoryOperation::query()
            ->with(['item' => fn ($q) => $q->withTrashed()])
            ->where('branch_id', $branchId)
            // By id, not by created_at: two operations recorded in the same second would
            // otherwise come back in whatever order the engine felt like, and page 2
            // could repeat a row from page 1.
            ->latest('id');

        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            $query->where('tx_type', $filters['type']);
        }

        if (! empty($filters['search'])) {
            // Escaped, then wrapped: a recipient typed with a % or an _ is a customer
            // name, not a wildcard, and LIKE would otherwise widen the page silently.
            $term = '%'.addcslashes((string) $filters['search'], '%_\\').'%';

            // Grouped, not chained: an ungrouped orWhere would escape the branch
            // predicate above it and put another branch's operations on the page.
            $query->where(fn ($q) => $q
                ->where('recipient_name', 'like', $term)
                ->orWhere('academic_id', 'like', $term)
                ->orWhere('code', 'like', $term));
        }

        return $query->paginate($perPage);
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * When a loan is due back: what the body asked for, or the default period.
     *
     * Only ever reached for a returnable item (spec §2.8). A date in the past is refused
     * rather than stored — a loan that was already overdue when it was handed out is a
     * typo, and it would sit at the top of every overdue report from the moment it was
     * created.
     */
    private function dueBackAt(?string $requested): Carbon
    {
        if ($requested === null || trim($requested) === '') {
            return now()->addDays(self::DEFAULT_LOAN_DAYS);
        }

        // The FormRequest has already established this parses; the service is also called
        // directly, so it is parsed defensively here too.
        try {
            $due = Carbon::parse($requested);
        } catch (\Exception) {
            throw ValidationException::withMessages([
                'dueBackAt' => 'The due-back date could not be read.',
            ]);
        }

        // copy(), because Illuminate\Support\Carbon is MUTABLE: endOfDay() on the instance
        // itself would silently store 23:59:59 for a caller who sent a time.
        // endOfDay() rather than comparing against now(): a date-only value parses to
        // midnight, so "due back today" would otherwise read as already overdue.
        if ($due->copy()->endOfDay()->isPast()) {
            throw ValidationException::withMessages([
                'dueBackAt' => 'A loan cannot be due back in the past.',
            ]);
        }

        return $due;
    }

    /**
     * The request row an operation may act on, with all three refusals in the order that
     * keeps them safe.
     *
     * 404 first (the row must exist), then 403, then 409. The branch check runs before
     * anything is written and before the state is disclosed, so a caller from a third
     * branch learns only that the id exists. This ordering is the direct lesson of the
     * Phase 1 close() bug, which accepted a foreign branch's id, answered 201, and
     * permanently burned that drawer's one closure slot.
     *
     * $ownerColumn is the side of the transfer the operation belongs to: the raiser
     * (`target_branch_id`) edits and cancels, the fulfiller (`source_branch_id`) actions.
     */
    private function pendingRequestFor(
        int $id,
        int $branchId,
        string $ownerColumn,
        string $forbiddenMessage
    ): InventorySupplyRequest {
        $supplyRequest = InventorySupplyRequest::findOrFail($id);

        if ((int) $supplyRequest->{$ownerColumn} !== $branchId) {
            throw AccountantApiException::forbidden($forbiddenMessage);
        }

        if ($supplyRequest->status !== SupplyRequestStatus::PENDING) {
            // 409, not 422: the body is fine, the row's state is what refuses. The
            // contract pins both the code and this message.
            throw AccountantApiException::conflict(self::NOT_PENDING_MESSAGE);
        }

        return $supplyRequest;
    }

    /**
     * The movement type a request body may name, as an enum.
     *
     * Checked here and not only in the FormRequest because the service is also called
     * directly, and because this is an authorisation rule wearing a validation error's
     * clothes: the five machine-generated types are refused not for being malformed but
     * for being somebody else's to write (spec §3.7).
     */
    private function clientAdjustmentType(int|string $type): InventoryAdjustmentType
    {
        $resolved = InventoryAdjustmentType::tryFrom((string) $type);

        if ($resolved === null || ! in_array($resolved, self::CLIENT_ADJUSTMENT_TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => 'A hand-written adjustment may only be damage, loss or correction. '
                    .'The other movement types are written by the shipment, claim and reconciliation paths that own them.',
            ]);
        }

        return $resolved;
    }

    /**
     * The body's `items[]` turned into "catalogue item id => what is on the shelf".
     *
     * The same item twice in one body is refused rather than merged or last-wins: two
     * counts of one shelf is a question only the caller can answer, and applying both
     * would chain their differences and land the quantity at neither figure.
     *
     * @param  array<int, array{itemId?: int|string, countedQty?: int}>  $items
     * @return Collection<int, int>
     */
    private function resolveCountedLines(array $items): Collection
    {
        $counted = collect();

        foreach ($items as $line) {
            // One definition, on the model — an id or a catalogue code (spec §2.6).
            $item = InventoryItem::resolve($line['itemId'] ?? '', 'items');

            if ($counted->has($item->id)) {
                throw ValidationException::withMessages([
                    'items' => 'Item "'.$item->code.'" is counted on more than one line. Send it once, with the total on the shelf.',
                ]);
            }

            $counted->put((int) $item->id, (int) ($line['countedQty'] ?? 0));
        }

        return $counted;
    }

    /**
     * The catalogue row a supply-request body names, by `itemId` or by `itemTitle`.
     *
     * Spec §3.4: the contract's POST sends free text, but a request that cannot be linked
     * to a catalogue row can never move a unit of anything — approving it would generate
     * a shipment line pointing at nothing. So an unmatched title is a 422, not a row.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveRequestedItem(array $data): InventoryItem
    {
        if (isset($data['itemId'])) {
            return InventoryItem::resolve($data['itemId']);
        }

        $title = trim((string) ($data['itemTitle'] ?? ''));

        $item = InventoryItem::where('title', $title)->first();

        if (! $item) {
            throw ValidationException::withMessages([
                'itemTitle' => "No catalogue item is titled \"{$title}\". Send itemId instead, or add the item to the catalogue first.",
            ]);
        }

        return $item;
    }

    /**
     * Who is being asked to fulfil the request. The contract's body names nobody: in
     * practice a branch asks the warehouse, so that is the default.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveSourceBranch(array $data, int $targetBranchId): Branch
    {
        $source = isset($data['sourceBranchId'])
            ? Branch::find((int) $data['sourceBranchId'])
            : Branch::where('is_main_warehouse', true)->first();

        if (! $source) {
            throw ValidationException::withMessages([
                'sourceBranchId' => isset($data['sourceBranchId'])
                    ? 'The branch asked to fulfil this request does not exist.'
                    : 'No branch is flagged as the main warehouse, so there is nobody to fulfil this request.',
            ]);
        }

        if ($source->id === $targetBranchId) {
            throw ValidationException::withMessages([
                'sourceBranchId' => 'A branch cannot request stock from itself.',
            ]);
        }

        return $source;
    }

    /**
     * The pending shipment an approval generates (spec §4.3).
     *
     * Nothing moves yet: dispatch is a separate decision taken in ShipmentService, and it
     * is dispatch — not approval — that touches stock. So no availability check belongs
     * here; the warehouse is free to approve today what it will pick tomorrow.
     */
    private function openShipmentFor(InventorySupplyRequest $supplyRequest, int $approvedQty, int $employeeId): Shipment
    {
        // Nullable in the catalogue; shipment_items.unit_cost_usd is not.
        $unitCost = (float) ($supplyRequest->item?->unit_cost_usd ?? 0);

        $shipment = Shipment::create([
            'code' => 'SHP-'.Str::uuid(),                      // rewritten below, as for REQ-
            'inventory_supply_request_id' => $supplyRequest->id,
            'source_branch_id' => $supplyRequest->source_branch_id,
            'target_branch_id' => $supplyRequest->target_branch_id,
            'transfer_type' => $this->transferType(
                $supplyRequest->source_branch_id,
                $supplyRequest->target_branch_id
            )->value,
            'status' => ShipmentStatus::PENDING->value,
            'items_value_usd' => $unitCost * $approvedQty,
            'items_summary' => $supplyRequest->item_title,
            'created_by' => $employeeId,
        ]);

        $shipment->update(['code' => 'SHP-'.$shipment->id]);

        ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'inventory_item_id' => $supplyRequest->inventory_item_id,
            'quantity' => $approvedQty,
            // Frozen at line creation, for the same reason as Phase 1's rate_used: a
            // shipment valued a year later must show the cost that applied when it moved.
            'unit_cost_usd' => $unitCost,
        ]);

        return $shipment;
    }

    /**
     * Derived from the two branches' `is_main_warehouse` flags, never accepted from the
     * client (spec §3.5) — a caller who could label a branch_to_branch move
     * main_to_branch would put the warehouse reports permanently out of step with stock.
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
     * The relations SupplyRequestResource reads, loaded in one go rather than one query
     * per key. withTrashed() on the catalogue side so a request for an item retired since
     * it was raised still shows what it was for.
     */
    private function withContext(InventorySupplyRequest $supplyRequest): InventorySupplyRequest
    {
        return $supplyRequest->load([
            'item' => fn ($query) => $query->withTrashed(),
            'sourceBranch',
            'targetBranch',
        ]);
    }

    /**
     * Every stock row a location holds, newest catalogue join included.
     *
     * withTrashed() on the item so a retired catalogue entry that still has units on the
     * shelf is listed with its title rather than a null one — the units are real whether
     * or not the institute still sells them.
     *
     * Ordered by item id rather than by title: ordering by a joined string column would
     * need a join and a collation that MySQL and SQLite agree on, and the id is stable.
     *
     * @return EloquentCollection<int, InventoryStock>
     */
    private function stockRows(int $branchId): EloquentCollection
    {
        return InventoryStock::query()
            ->with(['item' => fn ($query) => $query->withTrashed()])
            ->where('branch_id', $branchId)
            ->orderBy('inventory_item_id')
            ->get();
    }

    /**
     * Which shelf `addStockItem()` is stocking, and the branch rule that guards it.
     *
     * A present `branchId` is the URL's `{branchId}` and must be the caller's own — you
     * stock your own shelf (spec §4.1). Absent, the target is the main warehouse, which
     * is how `POST /inventory/main/items` reaches this method with no branch segment of
     * its own.
     *
     * @param  array<string, mixed>  $data
     */
    private function stockingLocation(array $data, int $branchId): int
    {
        if (($data['branchId'] ?? null) !== null) {
            if ((int) $data['branchId'] !== $branchId) {
                throw AccountantApiException::forbidden(
                    'Unauthorized. You may only add stock at your own branch.'
                );
            }

            return $branchId;
        }

        $main = Branch::where('is_main_warehouse', true)->first();

        if (! $main) {
            // The same treatment mainStock() gives it: an install nobody has configured
            // is a 422 the caller can read, not a 500 production swallows. Nothing in
            // the API can set the flag, so the fix is a seeder run, not a retry.
            throw ValidationException::withMessages([
                'branch' => 'No branch is flagged as the main warehouse. Stock cannot be added to it until one is.',
            ]);
        }

        return (int) $main->id;
    }

    /**
     * The catalogue row a stocking body names: an existing one when its `code` already
     * exists, otherwise a new one.
     *
     * Reusing on a code match is the point. `inventory_items.code` is unique and the
     * catalogue is institute-wide (there is no per-branch catalogue), so a second branch
     * shelving 'MN-BK-101' is stocking the item that already exists — inserting again
     * would raise a unique violation and answer 500 to a request that is entirely
     * reasonable. The existing row is NOT edited: a branch putting a book on its shelf
     * does not get to restate the institute's price for it.
     *
     * @param  array<string, mixed>  $data
     */
    private function catalogueRowFor(array $data): InventoryItem
    {
        $code = trim((string) ($data['code'] ?? ''));

        if ($code !== '') {
            $existing = InventoryItem::where('code', $code)->first();

            if ($existing) {
                return $existing;
            }
        }

        $item = InventoryItem::create([
            // A placeholder when the body named no code, rewritten from the row id two
            // lines down inside the caller's transaction — the same treatment REQ- and
            // SHP- get, and for the same reason: the column is unique and NOT NULL.
            'code' => $code !== '' ? $code : 'ITM-'.Str::uuid(),
            'title' => $data['title'],
            'category' => $data['category'],
            'unit_cost_usd' => (float) ($data['unitCostUSD'] ?? 0),
            // Nullable in the catalogue, and left null rather than zeroed: "free" and
            // "not for sale" are different facts and both are real here.
            'unit_price_usd' => $data['unitPriceUSD'] ?? null,
            'is_returnable' => (bool) ($data['isReturnable'] ?? false),
            'is_active' => true,
        ]);

        if ($code === '') {
            $item->update(['code' => 'ITM-'.$item->id]);
        }

        return $item;
    }

    /**
     * Spec §2.2: the cancelled currency is accepted as a key and refused as a value.
     *
     * The government cancelled it before a line of this API was written and three phases
     * of schema carry two legs, so there is nowhere to put it. Answering 201 and dropping
     * it would leave a cashier's drawer short by whatever they were handed, with the
     * receipt agreeing that nothing was taken. Both spellings the v4 bodies use are
     * checked, because a leg refused under one name and ignored under the other is the
     * same silent loss.
     *
     * @param  array<string, mixed>  $data
     */
    private function refuseCancelledCurrency(array $data): void
    {
        foreach (['sypOld', 'sypOldAmount'] as $key) {
            if ((float) ($data[$key] ?? 0) != 0.0) {
                throw ValidationException::withMessages([
                    $key => 'The old Syrian pound was cancelled and cannot be recorded. '
                        .'Take the payment in USD or in the new pound, or record it as zero.',
                ]);
            }
        }
    }

    /**
     * The hand-over type, as an enum.
     *
     * Checked here as well as in the FormRequest because the service is also called
     * directly, and because the value decides the DIRECTION of the stock movement — a
     * value that fell through unrecognised would decide it by accident.
     */
    private function dispenseTxType(int|string $type): InventoryTxType
    {
        $resolved = InventoryTxType::tryFrom((string) $type);

        if ($resolved === null) {
            throw ValidationException::withMessages([
                'txType' => 'A dispense is a sale, an issue or a return.',
            ]);
        }

        return $resolved;
    }

    /** Who took the stock, as an enum. Same reasoning as dispenseTxType(). */
    private function recipientCategory(int|string $category): RecipientCategory
    {
        $resolved = RecipientCategory::tryFrom((string) $category);

        if ($resolved === null) {
            throw ValidationException::withMessages([
                'recipientCategory' => 'The recipient is a student, a teacher or an administrator.',
            ]);
        }

        return $resolved;
    }

    /**
     * The `students` row a typed academic id names, or null (spec §3.2).
     *
     * Only ever looked up for a student recipient: a teacher's staff number could
     * coincidentally match a student_code, and resolving it would attach somebody else's
     * student id to the operation and to the ledger row behind it.
     *
     * A miss is null, not a refusal. The clerk is holding the item and the person in
     * front of them; an id they mistyped is worth recording as typed rather than
     * refusing the sale over.
     */
    private function studentBehind(?string $academicId, RecipientCategory $category): ?Student
    {
        $academicId = trim((string) $academicId);

        if ($category !== RecipientCategory::STUDENT || $academicId === '') {
            return null;
        }

        return Student::where('student_code', $academicId)->first();
    }
}
