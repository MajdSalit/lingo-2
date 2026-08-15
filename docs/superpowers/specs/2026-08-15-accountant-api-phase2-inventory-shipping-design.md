# Accountant Role API — Phase 2 Design: Inventory & Shipping

**Date:** 2026-08-15
**Source contract:** Postman collection *"Academy & Finance Management System API - v3"*, folder
**`2. المخزون والشحن`** — 13 requests.
**Predecessor:** [Phase 1 design](2026-08-13-accountant-role-api-phase1-design.md) (32 endpoints, merged)
**Status:** approved design, pending implementation plan

---

## 1. Why this phase was deferred

Phase 1's spec recorded folder 2 as **0% backed**: not one physical-stock table exists
anywhere in the schema. `library_files` is the *digital* library (`path`, `size_bytes`,
`file_type`) and is unrelated. Building it meant shaping a whole subsystem, so it was
split out.

This phase builds that subsystem: **8 new tables, 1 modified column, 13 endpoints, 2
services.**

---

## 2. Cross-cutting decisions

### 2.1 The main warehouse is a branch row, not a new location kind

The contract distinguishes `المستودع الرئيسي` (main warehouse) from branches, and
`transferType` carries `main_to_branch`. The obvious modelling is a nullable
`branch_id` where `NULL` means "main".

**Rejected.** MySQL's `UNIQUE` treats every `NULL` as distinct, so
`UNIQUE(inventory_item_id, branch_id)` would silently permit unlimited duplicate stock
rows for the main warehouse — the one location where a duplicate is most damaging.

**Decision:** `branches` gains `is_main_warehouse` (boolean, default false) and the main
warehouse is a real `branches` row. Every stock/shipment/adjustment FK is
`branch_id NOT NULL`, the unique index works, and `transfer_type` is *derived* from the
two flags rather than trusted from the client.

Exactly one row may carry the flag. The seeder sets it; nothing in the API can.

### 2.2 Inventory models do NOT use `BelongsToBranch`

Logistics is cross-branch by nature: `GET /inventory/branch/{branchId}` takes the branch
as a path parameter, an approver at the main warehouse actions a request raised by
Damascus, and a shipment has two branches. A global scope keyed on the caller's branch
would make all of that unreachable — and Phase 1 proved the trait is *inert* whenever
`auth()->check()` is false, which hid real bugs.

**Decision:** follow the documented **explicit-branch** pattern
(`InstituteController::branchId()`), not the implicit one. Branch predicates are written
into every query by hand.

The authorisation rule that replaces the scope:

| Operation | Branch rule |
|---|---|
| Any **read** (`inventory/main`, `inventory/branch/{id}`, `shipments`, `reconciliation`) | any branch — cross-branch visibility is the feature |
| `POST /inventory/requests` | caller's branch must be `targetBranchId` (you request stock *for yourself*) |
| `PUT /inventory/requests/{id}` and `DELETE` | caller's branch must be the request's `target_branch_id` (the raiser edits) |
| `PUT /inventory/requests/{id}/action` | caller's branch must be the request's `source_branch_id` (the fulfiller decides) |
| `POST /shipments` | caller's branch must be the source |
| `PUT /shipments/{id}/status` | `in_transit` → source branch; `delivered` → target branch; `cancelled` → either |
| `POST /inventory/adjustments` | caller's branch must equal `branchId` |
| `POST /inventory/reconciliation/apply` | caller's branch must equal `branchId` |
| `POST /students/{id}/deliverables/claim` | caller's branch must equal `branchId` |

Violations answer **403**, reusing Phase 1's message shape. This is the direct lesson from
the Phase 1 bug where `close()` accepted a foreign branch's `treasury_id` and permanently
burned that drawer's unique closure slot.

### 2.3 Stock only ever moves through `inventory_adjustments`

`inventory_stocks.quantity` is a cached running total. **No service may write it without
writing a matching `inventory_adjustments` row in the same transaction**, carrying
`quantity_before`, `quantity_change` and `quantity_after`. That makes the ledger
replayable and every discrepancy attributable.

`inventory_adjustments` has no `deleted_at`. It is append-only, like `main_treasury_logs`
— but enforced by convention and a test, **not** a MySQL trigger: Phase 1's
`prevent_treasury_logs_deletion` trigger had to be driver-guarded because
`SIGNAL SQLSTATE` is not SQLite syntax and CI runs SQLite. A second trigger would be a
second thing to guard for no extra safety.

Every mutation takes `lockForUpdate()` on the `inventory_stocks` row first. Two accountants
claiming the last copy of a book must not both succeed.

### 2.4 Lock order

Phase 1 shipped two deadlocks by inverting lock order. The canonical order there was
**enrolment → fines → treasury**. This phase extends it, and the rule is absolute:

> **stock → shipment → treasury**

Within stock, rows are locked in ascending **`inventory_item_id`, then `branch_id`** —
**not** ascending `inventory_stocks.id`. A first-ever movement at a branch has no stock row
yet, so it has no stock id; item id is the only key every movement is guaranteed to carry.
The branch tie-break exists because a batch spanning two branches (a transfer applied in one
call) otherwise has no deterministic order at all.

This total order lives in exactly one place, `InventoryMovementService::applyMany()`. **No
caller may sort for itself** — two writers using two different total orders is precisely the
inversion the rule exists to prevent.

### 2.5 The shipping fee is a treasury expense

This is the accountant's inventory module, not a warehouse app — the contract returns
`shippingFeeUSD` / `itemsValueUSD` / `totalAmountUSD` for exactly that reason.

**Decision:** when a shipment moves to `in_transit` (dispatch — the carrier is engaged) and
`shipping_fee_usd > 0`, the service books one `TreasuryService::record()` **expense** at the
**source** branch, category `shipping`, `paid_usd = shipping_fee_usd`. The resulting log id
is stored on `shipments.treasury_log_id`.

`TreasuryCategory` gains `SHIPPING = 'shipping'`. `main_treasury_logs.category` is a plain
nullable string with no DB constraint, so this is a code-only change.

Consequences accepted, and documented in the code:

- Dispatching a fee-bearing shipment **fails** if no exchange rate is set. That is
  Phase 1's deliberate guard (`record()` refuses USD without a rate rather than booking at
  1:1, a 15,000× error that hides behind a self-consistent receipt). Not weakened here.
- Cancelling an already-dispatched shipment does **not** auto-reverse the expense. The
  carrier was paid. Reversal is the accountant's explicit act through
  `POST /treasury/transactions/{id}/reverse`. Recorded as an open item, not a silent
  behaviour.

### 2.6 String contract ids

The contract's ids are human SKUs — `MN-BK-101`, `REQ-601`, `SHP-8801`. Phase 1 settled on
integer `id` in every response.

**Decision:** keep both. Every new table gets an integer PK **and** a unique `code` string.
Responses carry `"id": 12, "code": "MN-BK-101"`. Path/body parameters that name an item
(`itemId`) accept **either** an integer id or the `code` string, resolved by one shared
helper — so a frontend written against the mock keeps working.

`code` is generated server-side for requests (`REQ-###`) and shipments (`SHP-###`) from the
row id after insert; item codes are author-supplied catalogue data.

### 2.7 Reconciliation needs a way to record a count without applying it

`GET /inventory/reconciliation` returns discrepancies between system stock and a *field*
count. But the only other endpoint, `POST .../apply`, both records and applies — so GET
would be permanently empty.

**Decision (documented superset):** `POST /inventory/reconciliation/apply` accepts an
optional `"apply"` boolean, **default `true`**. The default path is byte-identical to the
contract. `"apply": false` records the counts and leaves them open, which is what makes GET
meaningful. GET returns counts where `applied_at IS NULL`.

### 2.8 A "claim" may be a loan

The branch stats block asks for `activeLoansCount`, and nothing in the schema models a
loan. Rather than stub the number:

`inventory_items.is_returnable` marks stock that comes back (a lent textbook).
`student_deliverables` carries `due_back_at` and `returned_at`.
`activeLoansCount` = deliverables at the branch whose item is returnable and
`returned_at IS NULL`. Real, not stubbed.

Non-returnable claims (a certificate, a printed workbook) simply never set those columns.

### 2.9 Deliverables reuse the Phase 1 arrears definition

The contract's 403 is `"الطالب محظور بسبب متأخرات مالية"`. Phase 1 established
`StudentFinanceService::REMAINING_SQL` as the **single** definition of student debt —
fee *and* fines. Phase 1 had a live bug where `total_price - paid` was used instead and a
student owing only fines collected a certificate.

**Decision:** the claim gate calls `StudentFinanceService::outstandingFor()`. It does not
re-derive debt. `InventoryService` depends on `StudentFinanceServiceInterface`.

---

## 3. Schema

### 3.1 Modified

| Table | Change | Why |
|---|---|---|
| `branches` | `+ is_main_warehouse` boolean, default `false` | §2.1 |

### 3.2 New — `inventory_items` (catalogue, institute-wide)

```
id
code             string unique             -- 'MN-BK-101'
title            string
category         string                    -- 'كتب دراسية'  (§3.3 below)
unit_cost_usd    decimal(15,2) default 0   -- what the institute pays
unit_price_usd   decimal(15,2) nullable    -- what a student pays
is_returnable    boolean default false     -- §2.8
is_active        boolean default true
timestamps, softDeletes
index(category)
```

No `branch_id`: the catalogue is one institute-wide list, **stock** is per-location.

`category` is a plain string, not a lookup table. The contract only ever reads it back as a
label and never lists categories; a join table would buy nothing.

### 3.3 New — `inventory_stocks`

```
id
inventory_item_id  FK inventory_items cascadeOnDelete
branch_id          FK branches restrictOnDelete
quantity           integer default 0
min_quantity       integer default 0
timestamps
unique(inventory_item_id, branch_id)
index(branch_id)
```

`status` is **derived, never stored**: `quantity <= 0` → `out_of_stock`;
`quantity <= min_quantity` → `low_stock`; else `in_stock`.

`quantity` is a signed `integer` deliberately. A correction that would drive stock negative
is rejected in the service with a 422 — but if a bug ever gets past it, the row must be able
to *hold* the wrong number so it shows up in reconciliation, rather than wrapping or
throwing at the driver.

### 3.4 New — `inventory_supply_requests`

```
id
code                  string unique          -- 'REQ-601'
inventory_item_id     FK restrictOnDelete
item_title            string                 -- frozen copy of what was typed
source_branch_id      FK branches restrictOnDelete   -- who fulfils
target_branch_id      FK branches restrictOnDelete   -- who receives
requested_qty         unsignedInteger
approved_qty          unsignedInteger nullable
status                string default 'pending'  -- pending|approved|rejected|cancelled
reason                text nullable
rejection_reason      text nullable
requested_by          FK employees restrictOnDelete
actioned_by           FK employees nullable nullOnDelete
actioned_at           timestamp nullable
timestamps, softDeletes
index(source_branch_id, status)
index(target_branch_id, status)
```

The contract's `POST` body sends `itemTitle` (free text), not an id. Storing free text alone
would make the request unlinkable to stock and the approval unable to move anything.
**Decision:** accept `itemId` *or* `itemTitle`; resolve to a catalogue row (exact title
match when only a title is given) and **422** if it does not resolve. `item_title` keeps the
typed text for the audit trail.

### 3.5 New — `shipments`

```
id
code                         string unique   -- 'SHP-8801'
inventory_supply_request_id  FK nullable nullOnDelete
source_branch_id             FK branches restrictOnDelete
target_branch_id             FK branches restrictOnDelete
transfer_type                string   -- main_to_branch|branch_to_main|branch_to_branch
status                       string default 'pending'  -- pending|in_transit|delivered|cancelled
shipping_fee_usd             decimal(15,2) default 0
items_value_usd              decimal(15,2) default 0
items_summary                text nullable
carrier                      string nullable
tracking_no                  string nullable
treasury_log_id              FK main_treasury_logs nullable nullOnDelete   -- §2.5
created_by                   FK employees restrictOnDelete
dispatched_at                timestamp nullable
delivered_at                 timestamp nullable
timestamps, softDeletes
index(status), index(source_branch_id), index(target_branch_id)
```

`totalAmountUSD` is **computed** (`shipping_fee_usd + items_value_usd`), never stored — a
stored total is a third number that can disagree with the two it sums.

`items_value_usd` is recomputed from `shipment_items` whenever lines change, at
`SUM(quantity * unit_cost_usd)`.

`transfer_type` is derived from the two branches' `is_main_warehouse` flags, not accepted
from the client.

### 3.6 New — `shipment_items`

```
id
shipment_id        FK shipments cascadeOnDelete
inventory_item_id  FK restrictOnDelete
quantity           unsignedInteger
unit_cost_usd      decimal(15,2) default 0   -- frozen at line creation
timestamps
unique(shipment_id, inventory_item_id)
```

`unit_cost_usd` is copied from the catalogue at line creation. A shipment valued a year
later must show the cost that applied when it moved — the same reasoning as Phase 1's
`rate_used`.

### 3.7 New — `inventory_adjustments` (append-only movement ledger)

```
id
inventory_item_id  FK restrictOnDelete
branch_id          FK branches restrictOnDelete
type               string   -- damage|loss|correction|reconciliation
                            -- |shipment_out|shipment_in|student_claim|student_return
quantity_change    integer   -- signed; the only signed quantity in the schema
quantity_before    integer
quantity_after     integer
reason             text nullable
shipment_id        FK nullable nullOnDelete
student_id         FK nullable nullOnDelete
performed_by       FK employees restrictOnDelete
timestamps
index(branch_id, inventory_item_id)
index(created_at)
```

No `softDeletes`. §2.3.

### 3.8 New — `inventory_physical_counts`

```
id
inventory_item_id FK cascadeOnDelete
branch_id         FK branches restrictOnDelete
system_qty        integer     -- snapshot when the count was recorded
counted_qty       integer
counted_by        FK employees restrictOnDelete
applied_at        timestamp nullable
applied_by        FK employees nullable nullOnDelete
timestamps
index(branch_id, applied_at)
```

`system_qty` is snapshotted rather than read live, so a discrepancy recorded on Monday still
reads correctly after Tuesday's shipment. The *applied* adjustment recomputes against live
stock inside the lock.

That recompute needs a primitive the movement service did not originally expose.
`apply()` takes a **signed delta**, not a target quantity, so a caller cannot say "make this
shelf equal 30" — and computing the delta from an *unlocked* read is the exact silent
corruption this design exists to prevent: `apply()`'s own locking read sees the latest
committed row, so the ledger stays perfectly self-consistent while the resulting quantity
quietly misses the count.

So `InventoryMovementService` also exposes
`lockedQuantities(int $branchId, array $itemIds): array`, which takes the locks **in the
same key order `applyMany()` sorts on** and carries the same must-be-in-a-transaction guard.
The ordering therefore still lives in exactly one class. The rejected alternatives were a
no-op zero movement per item purely to read back `quantity_after` (ledger noise describing a
movement that never happened), and an ordered `lockForUpdate()` written inside
`InventoryService` — which would re-encode the total lock order in a caller and break §2.4.

### 3.9 New — `student_deliverables`

```
id
student_id              FK students cascadeOnDelete
inventory_item_id       FK restrictOnDelete
branch_id               FK branches restrictOnDelete
quantity                unsignedInteger default 1
unit_price_usd          decimal(15,2) default 0   -- frozen at claim
claimed_at              timestamp
due_back_at             timestamp nullable        -- §2.8
returned_at             timestamp nullable
delivered_by            FK employees restrictOnDelete
inventory_adjustment_id FK nullable nullOnDelete
timestamps
index(student_id)
index(branch_id, returned_at)
```

---

## 4. Endpoints

All under the existing `accountant` prefix inside the `auth:sanctum` group. Response
envelope is Phase 1's `{ status, message, data }` with `pagination` as a **root-level
sibling**, matching `CertificateController::index()`.

| # | Method | Path | Service method |
|---|---|---|---|
| 1 | GET | `/accountant/inventory/main` | `InventoryService::mainStock()` |
| 2 | GET | `/accountant/inventory/branch/{branchId}` | `InventoryService::branchStock()` |
| 3 | POST | `/accountant/inventory/requests` | `InventoryService::createRequest()` |
| 4 | PUT | `/accountant/inventory/requests/{id}/action` | `InventoryService::actionRequest()` |
| 5 | PUT | `/accountant/inventory/requests/{id}` | `InventoryService::updateRequest()` |
| 6 | DELETE | `/accountant/inventory/requests/{id}` | `InventoryService::cancelRequest()` |
| 7 | GET | `/accountant/shipments` | `ShipmentService::list()` |
| 8 | POST | `/accountant/shipments` | `ShipmentService::create()` |
| 9 | PUT | `/accountant/shipments/{id}/status` | `ShipmentService::updateStatus()` |
| 10 | POST | `/accountant/inventory/adjustments` | `InventoryService::adjust()` |
| 11 | GET | `/accountant/inventory/reconciliation` | `InventoryService::reconciliation()` |
| 12 | POST | `/accountant/inventory/reconciliation/apply` | `InventoryService::applyReconciliation()` |
| 13 | POST | `/accountant/students/{id}/deliverables/claim` | `InventoryService::claimDeliverable()` |

### 4.1 Stats blocks are all real, none stubbed

`GET /inventory/main`:

| Contract key | Derivation |
|---|---|
| `totalMainStock` | `SUM(quantity)` over main-warehouse stock rows |
| `dispatchedToBranchesThisMonth` | `SUM(shipment_items.quantity)` for shipments out of main with `dispatched_at` in the current month |
| `pendingBranchRequests` | supply requests where `source_branch_id = main` and `status = 'pending'` |
| `lowStockAlerts` | main stock rows where `quantity <= min_quantity` — **including empty shelves** |

`GET /inventory/branch/{branchId}`:

| Contract key | Derivation |
|---|---|
| `totalItems` | `SUM(quantity)` at that branch (the mock's 480 against per-item 35 and 3 is a unit total, not a row count) |
| `lowStockCount` | rows where `0 < quantity <= min_quantity` |
| `outOfStockCount` | rows where `quantity <= 0` |
| `activeLoansCount` | §2.8 |

Month boundaries use `>= startOfMonth` / `<= endOfMonth` on a **datetime** column. Phase 1
lost a whole closing day four separate times to `whereBetween` against dates — that mistake
is not repeated.

**`lowStockAlerts` is deliberately broader than the branch endpoint's `lowStockCount`.**
The branch block has a separate `outOfStockCount`, so its low-stock figure excludes empty
shelves (`0 < quantity <= min_quantity`). The main block has no out-of-stock counterpart in
the contract, so an item at zero would go unreported by any stat if `lowStockAlerts` excluded
it — an empty warehouse shelf is the most urgent alert there is. Consequence, accepted: a
zero-quantity main item is counted under `lowStockAlerts` while its own row reads
`out_of_stock`. Alerts is a superset of the status, not a synonym for it.

### 4.2 The shipment status ladder

`pending → in_transit → delivered`. `cancelled` is reachable from `pending` and
`in_transit` only; `delivered` is terminal.

Anything not on that ladder answers **400**, in two flavours, because one message cannot
tell the truth about both:

- **backwards** (`delivered → in_transit`, `in_transit → pending`) gets the contract's
  string verbatim, `لا يمكن التراجع إلى حالة شحن سابقة` — "you cannot go *back*".
- **off-ladder** — skipping a rung (`pending → delivered`) or leaving a terminal state —
  gets its own string. The contract does not illustrate these, and telling a caller who
  tried to skip forwards that they "cannot go back" is simply false.

Skipping is refused rather than tolerated for a substantive reason: `pending → delivered`
would put units on the target's shelf that were never taken off the source's, which is the
one way this subsystem can invent stock out of nothing.

Side effects, all inside one `DB::transaction`:

| Transition | Effect |
|---|---|
| → `in_transit` | hand every line to `InventoryMovementService::applyMany()`, which owns the lock order (§2.4); reject if any line exceeds available; decrement; write `shipment_out` adjustments; stamp `dispatched_at`; book the shipping-fee expense (§2.5) |
| → `delivered` | lock target stock rows (`firstOrCreate` at 0 if the branch has never held the item); increment; write `shipment_in` adjustments; stamp `delivered_at` |
| → `cancelled` from `in_transit` | return the stock to source: increment + `correction` adjustments. Stock in transit is not lost because the paperwork was cancelled |
| → `cancelled` from `pending` | no stock effect |

### 4.3 Request approval generates a shipment

`PUT /inventory/requests/{id}/action` with `action: "approve"` creates a `pending` shipment
in the same transaction — source/target copied from the request, one `shipment_items` line
of `approvedQty` (defaulting to `requested_qty`), `transfer_type` derived. The response
returns `shipmentId`, per contract.

`action: "reject"` requires a reason, stores it in `rejection_reason`, creates nothing.

Both are rejected with **409** unless the request is still `pending`.

---

## 5. Services, decorators, bindings

Two services, both role-foldered and both wrapped in the standard pipeline:

```
app/Interfaces/Accountant/InventoryServiceInterface.php
app/Interfaces/Accountant/ShipmentServiceInterface.php
app/Services/Accountant/InventoryService.php
app/Services/Accountant/ShipmentService.php
app/Decorators/Accountant/InventoryService/{Cached,Logged}InventoryService.php
app/Decorators/Accountant/ShipmentService/{Cached,Logged}ShipmentService.php
```

Bound in `AppServiceProvider::register()` as `Logged(Cached(Base))`, in the existing
Accountant block. **A service not registered there fails to resolve** — this is the single
most common way to break the app.

`ShipmentService` depends on `InventoryServiceInterface`? **No** — on the concrete
`InventoryService`'s stock-movement helper would create a decorator cycle. Instead the
stock-movement primitive (`applyMovement(item, branch, delta, type, ctx)`) lives in a small
shared **`InventoryMovementService`** (undecorated, like `FileStorageService`) that both
services inject. This keeps "stock only moves via an adjustment" true in one place.

Its methods are `apply()` and `applyMany()` (an earlier draft of this line said
`applyMovement()`; the built names are the ones above).

**`apply()` throws unless it is already inside a transaction.** Note that this guard is
*inert under test*: `RefreshDatabase` wraps every test in a transaction, so a service method
that forgot its own `DB::transaction()` still passes. A green suite is not evidence that
callers wrapped their writes — read the call site.

### 5.1 Cache

One version counter for the whole subsystem: **`inventory_version`**. Every write in either
service bumps it. Over-invalidation is deliberate — a shipment delivery changes main stock,
branch stock, the shipment list *and* the reconciliation view at once, and four counters
kept in sync by hand is exactly the class of bug Phase 1 hit.

Keys (TTL 3600, flat strings, no tags — per the project's documented shape):

```
inventory_main_v{n}
inventory_branch_v{n}_{branchId}
inventory_reconciliation_v{n}_{branchId}
shipments_v{n}_{branchId}_{status}_page_{p}_{perPage}
```

**Every key carries its branch.** Phase 1 shipped a live cross-branch leak by omitting it.

The counter is bumped with Phase 1's exact idiom — `Cache::add($key, 1, 3600)` *before*
`Cache::increment($key)`, inside `DB::afterCommit()`. `increment` on a missing key lands on
`1`, which is the read default, so a bump without the `add` is a silent no-op.

Page number comes from `request()->integer('page', 1)`, not a parameter, per the documented
convention.

---

## 6. Seeder

`InventoryItemSeeder` + `InventoryStockSeeder`, appended to `DatabaseSeeder`:

- flags the first branch as the main warehouse (`is_main_warehouse = true`)
- ~10 catalogue items across the contract's categories, including a `low_stock` and an
  `out_of_stock` case so the stats blocks have something to report
- one returnable item, so `activeLoansCount` is exercisable
- stock rows for main + every branch

No supply requests, shipments or adjustments are seeded. Those are the workflow under test;
seeding them would mask a broken write path behind plausible read output.

---

## 7. Testing

Mirrors Phase 1's layout:

```
tests/Unit/Services/Accountant/InventoryServiceTest.php
tests/Unit/Services/Accountant/InventoryMovementTest.php
tests/Unit/Services/Accountant/ShipmentLifecycleTest.php
tests/Unit/Services/Accountant/DeliverableClaimGateTest.php
tests/Feature/Accountant/InventoryEndpointsTest.php
tests/Feature/Accountant/ShipmentEndpointsTest.php
```

Non-negotiable cases, each one a Phase 1 bug class:

1. **No MySQL-only SQL.** CI runs SQLite. Verified by running the suite on both drivers.
2. **Cross-branch cache isolation** — branch A's stock read must not serve branch B.
3. **Ledger completeness** — after any stock change, `quantity_after` on the newest
   adjustment equals `inventory_stocks.quantity`. Asserted for every mutation path.
4. **Backwards status transition** → 400, and the row is unchanged.
5. **Foreign-branch mutation** → 403, and *nothing is written* (the Phase 1 `close()` bug
   returned 201 and burned a unique slot).
6. **Nonexistent item / branch / student** → 404 or 422, never a successful write
   (Phase 1's `payout()` paid instructor `999999`).
7. **Arrears gate** — a student owing only a *fine* is blocked, not just one owing fees.
8. **Dispatch without an exchange rate** and a non-zero fee → the documented failure, not a
   1:1 booking.
9. **Concurrency** — two claims of the last unit; exactly one succeeds. (MySQL only;
   `lockForUpdate()` is a no-op on SQLite, so this test is skipped there and the guard is
   verified manually.)

Route coverage is asserted by extending the existing
`tests/Feature/Accountant/AccountantRouteCoverageTest.php`, and schema shape by
`AccountantSchemaTest.php`.

---

## 8. Out of scope

- **Purchase orders / supplier management.** Stock enters the main warehouse through a
  `correction` adjustment. The contract has no purchasing endpoint.
- **Reversing a shipping-fee expense on cancellation** (§2.5) — deliberate, recorded as an
  open item.
- **Selling a deliverable.** `unit_price_usd` is frozen onto the claim row but no treasury
  income is booked; the contract's claim endpoint takes no payment. Wiring claims to
  student billing is a later decision.
- **Authorization beyond `auth:sanctum`.** Unchanged from Phase 1: the codebase has no
  policy or middleware layer, and the Admin design docs state that is deliberate. Branch
  rules in §2.2 are enforced *in the services*, which is the only enforcement point that
  exists.
- **PDF / Excel export of inventory reports**, pending `barryvdh/laravel-dompdf`.
- Phase 3 (courses & batches, audit logs, staff tasks, backups, notifications) — 10
  endpoints, still deferred.

---

## 9. ERD

`branches` gains one row (`is_main_warehouse`), and the 8 new tables are drawn as a second
band beneath the Phase 1 finance cluster in
`Management - komy- v2 - Copy.drawio`, in the same `#f8cecc/#b85450` fill.

Target: **257 → 265 tables.** As in Phase 1, FK *columns* carry their markers but
relationship **edges are not drawn** — that is manual layout work the owner does.
