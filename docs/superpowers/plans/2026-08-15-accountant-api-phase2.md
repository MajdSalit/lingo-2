# Accountant API — Phase 2 Implementation Plan (Inventory & Shipping)

**Design:** [Phase 2 spec](../specs/2026-08-15-accountant-api-phase2-inventory-shipping-design.md)
**Branch:** `feature/accountant-api`
**Scope:** 13 endpoints, 8 new tables, 1 modified column, 2 decorated services.

---

## Ground rules for every task

These are not suggestions. Each one is a bug Phase 1 actually shipped.

1. **No PHP on the host.** Every command runs through Docker:
   `docker compose exec -T laravel.test php artisan …`
2. **Octane caches compiled code.** After editing PHP:
   `docker compose restart laravel.test`, *then* `… php artisan cache:clear`. Never the
   reverse — clearing before the restart clears the old process's cache.
3. **One test-running agent at a time.** The MySQL `testing` schema is shared; two
   concurrent `artisan test` runs truncate each other and produce
   `Table 'password_reset_tokens' already exists`.
4. **CI runs SQLite.** No MySQL-only SQL, ever. `lockForUpdate()` is a silent no-op there,
   so a deadlock or race bug is invisible to CI — reason about lock order by hand.
5. **Lock order is `stock → shipment → treasury`.** Within stock, the order is ascending
   `inventory_item_id` then `branch_id` — **not** ascending `inventory_stocks.id`, which an
   earlier draft of this line said and which is not implementable (a first-ever movement at
   a branch has no stock row, so no stock id). That order lives in exactly one function,
   `InventoryMovementService::applyMany()`; **no caller may sort for itself**. Inverting it
   is how Phase 1 produced two real deadlocks, one confirmed with a live
   `ERROR 1205 lock wait timeout`.
6. **Never `whereBetween` a datetime against dates.** Use
   `>= $start->startOfDay()` / `<= $end->endOfDay()`. Phase 1 lost the closing day four
   times.
7. **Cache keys always carry the branch.** Phase 1 shipped a live cross-branch leak.
8. **Bump a version counter as** `Cache::add($k,1,3600); Cache::increment($k);` inside
   `DB::afterCommit()`. Increment alone on a missing key lands on `1`, which is the read
   default — a silent no-op.
9. **`pint` only on files you actually edited.** Never `pint app`. Never touch
   `routes/api.php` with it, and never touch anything under `Secretary*` — that code
   belongs to a teammate.
10. **Money and quantities are `decimal(15,2)` / `integer`.** Phase 1 shipped
    `float()` = `double(8,2)`, max 999,999.99, below a single course fee. SQLite ignores
    column widths, so CI will not catch a repeat.
11. Register every new service in `AppServiceProvider::register()`. An unregistered
    interface fails to resolve at runtime and no test that mocks it will notice.

---

## Task 1 — Schema, enums, models, seeders

**Files**

Migrations (`database/migrations/`), all dated `2026_08_15_2000xx`:

| File | Table |
|---|---|
| `..._200001_add_is_main_warehouse_to_branches_table.php` | modifies `branches` |
| `..._200002_create_inventory_items_table.php` | §3.2 |
| `..._200003_create_inventory_stocks_table.php` | §3.3 |
| `..._200004_create_inventory_supply_requests_table.php` | §3.4 |
| `..._200005_create_shipments_table.php` | §3.5 |
| `..._200006_create_shipment_items_table.php` | §3.6 |
| `..._200007_create_inventory_adjustments_table.php` | §3.7 |
| `..._200008_create_inventory_physical_counts_table.php` | §3.8 |
| `..._200009_create_student_deliverables_table.php` | §3.9 |

Copy the exact column list, types, nullability, FK delete behaviour and indexes from the
spec — it is normative. `shipments.treasury_log_id` must be declared **after**
`main_treasury_logs` exists (it does; that migration is dated `2026_08_07`).

The project rebuilds with `migrate:fresh`, so `branches` may alternatively be edited in
place — but a separate `add_…` migration is cleaner here and costs nothing.

Enums (`app/Enums/`):

- `InventoryStatus` — `IN_STOCK`, `LOW_STOCK`, `OUT_OF_STOCK`
- `InventoryAdjustmentType` — `DAMAGE`, `LOSS`, `CORRECTION`, `RECONCILIATION`,
  `SHIPMENT_OUT`, `SHIPMENT_IN`, `STUDENT_CLAIM`, `STUDENT_RETURN`
- `ShipmentStatus` — `PENDING`, `IN_TRANSIT`, `DELIVERED`, `CANCELLED`
- `SupplyRequestStatus` — `PENDING`, `APPROVED`, `REJECTED`, `CANCELLED`
- `ShipmentTransferType` — `MAIN_TO_BRANCH`, `BRANCH_TO_MAIN`, `BRANCH_TO_BRANCH`

Each gets `public static function values(): array { return array_column(self::cases(), 'value'); }`
— match `App\Enums\TreasuryCategory` exactly.

Add `case SHIPPING = 'shipping';` to `TreasuryCategory`.

Models (`app/Models/`): `InventoryItem`, `InventoryStock`, `InventorySupplyRequest`,
`Shipment`, `ShipmentItem`, `InventoryAdjustment`, `InventoryPhysicalCount`,
`StudentDeliverable`.

- **None of them use `BelongsToBranch`** (spec §2.2). This is deliberate; do not add it.
- `$fillable` must list every column a service writes. Phase 1 wasted a task on a test
  payload whose columns were not fillable, so the insert could never have run.
- Casts: decimals → `'decimal:2'`, booleans → `'boolean'`, timestamps → `'datetime'`,
  status/type columns → their enum class.
- `InventoryItem`, `InventorySupplyRequest` and `Shipment` use `SoftDeletes`.
  `InventoryStock`, `ShipmentItem`, `InventoryAdjustment`, `InventoryPhysicalCount` and
  **`StudentDeliverable`** do **not**.
  (Corrected during Task 3: an earlier draft of this line listed `StudentDeliverable` as
  soft-deleting, but spec §3.9 gives it `timestamps` only and the spec's column lists are
  normative. The trait without the column made *every* query on the model die with
  `Unknown column 'student_deliverables.deleted_at'`. Nothing in the 13 endpoints deletes a
  deliverable, and the row points at an append-only ledger entry, so soft-deleting it would
  be the exact stock/ledger divergence §2.3 forbids.)
- Relations both ways for everything the services traverse: `InventoryItem::stocks()`,
  `InventoryStock::item()/branch()`, `Shipment::items()/request()/source()/target()`,
  `InventoryAdjustment::item()/branch()/shipment()/student()/performer()`, etc.
- Add `Branch::isMainWarehouse()` or rely on the cast — either, but pick one and use it
  consistently.

Seeders: `InventoryItemSeeder`, `InventoryStockSeeder` per spec §6. Register both in
`DatabaseSeeder` **after** `BranchSeeder`. `InventoryItemSeeder` also flags branch 1 as the
main warehouse.

**Verify**

```
docker compose exec -T laravel.test php artisan migrate:fresh --seed
docker compose exec -T laravel.test env DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan migrate --no-interaction
docker compose exec -T laravel.test php artisan test --filter=AccountantSchemaTest
```

Both drivers must run the full chain clean. Report the actual output.

---

## Task 2 — `InventoryMovementService`, the single stock-movement primitive

**Files:** `app/Services/Accountant/InventoryMovementService.php` (no interface, no
decorator — undecorated like `FileStorageService`),
`tests/Unit/Services/Accountant/InventoryMovementTest.php`.

One public method, plus a batch form:

```php
public function apply(
    int $itemId, int $branchId, int $delta,
    InventoryAdjustmentType $type, int $employeeId, array $context = []
): InventoryAdjustment
```

`$context` may carry `reason`, `shipment_id`, `student_id`.

Contract of `apply()`:

1. **Must be called inside an existing `DB::transaction`.** Assert it:
   `if (DB::transactionLevel() === 0) throw new \LogicException(...)`. A movement that
   commits without its caller's other writes is exactly the corruption this service exists
   to prevent.
2. `InventoryStock::lockForUpdate()->firstOrCreate([...], ['quantity' => 0, 'min_quantity' => 0])`
   — `firstOrCreate` because a branch receiving an item for the first time has no row.
3. Reject a delta that would drive `quantity` below 0 with a `ValidationException`
   (422), message naming the item and the available quantity.
4. Write the `inventory_adjustments` row with `quantity_before`, `quantity_change`,
   `quantity_after`, then persist the new `quantity`. Both in the same transaction.
5. Return the adjustment.

Also provide:

```php
public function applyMany(array $movements, int $employeeId): array
```

which **sorts `$movements` by `inventory_item_id` ascending before locking** (ground rule
5) and calls `apply()` for each.

**Tests**

- a positive and a negative movement both write a ledger row whose `quantity_after`
  equals the stock row
- a movement below zero throws and writes **nothing** (assert both tables unchanged)
- `apply()` outside a transaction throws
- `applyMany` locks in ascending item order — assert the *created adjustment ids* follow
  ascending `inventory_item_id`, given deliberately unsorted input
- first-ever movement at a branch creates the stock row at 0 then applies

**Verify:** `php artisan test tests/Unit/Services/Accountant/InventoryMovementTest.php`

---

## Task 3 — `InventoryService` reads + controller + routes (endpoints 1–2)

**Files**

- `app/Interfaces/Accountant/InventoryServiceInterface.php`
- `app/Services/Accountant/InventoryService.php`
- `app/Http/Controllers/Api/Accountant/InventoryController.php`
- `app/Http/Resources/Accountant/InventoryItemStockResource.php`
- `routes/api.php` (Accountant group only — do not reformat the file)
- `tests/Feature/Accountant/InventoryEndpointsTest.php`

Declare the **whole** interface now (all of §4's `InventoryService::*` methods), so later
tasks only fill bodies and the decorators written in Task 8 do not need revisiting. Methods
added in Tasks 4/6/7 may `throw new \RuntimeException('not yet implemented')` until then —
but the signature must be final.

Implement `mainStock()` and `branchStock(int $branchId)` per spec §4.1. Both return a plain
array `['stats' => [...], 'items' => Collection<InventoryStock>]`.

- `mainStock()` resolves the main branch via `Branch::where('is_main_warehouse', true)->first()`
  and answers a clear error if none is flagged.
- Derive `status` from quantity/min_quantity (spec §3.3) — never store it.
- `dispatchedToBranchesThisMonth` joins `shipment_items` to `shipments` on
  `dispatched_at >= startOfMonth AND <= endOfMonth` (ground rule 6).

Controller follows `CertificateController` exactly: constructor-injected interface,
`branchId(Request)` helper, `noBranchResponse()` 403, `{status, message, data}` envelope.

Routes, inside the existing `Route::prefix('accountant')` group:

```php
Route::get('/inventory/main', [InventoryController::class, 'main']);
Route::get('/inventory/branch/{branchId}', [InventoryController::class, 'branch']);
```

**Tests:** both endpoints 200 for an authenticated accountant, 401 unauthenticated, 403
when the user has no employee record, stats numerically correct against seeded data, a
`low_stock` and an `out_of_stock` item present in the payload, and 404 for an unknown
branch.

---

## Task 4 — Supply requests (endpoints 3–6)

**Files:** `InventoryService` (+bodies), `app/Http/Requests/Accountant/`
(`StoreSupplyRequestRequest`, `UpdateSupplyRequestRequest`, `ActionSupplyRequestRequest`),
`app/Http/Resources/Accountant/SupplyRequestResource.php`, controller, routes, tests.

Shared helper (put it on `InventoryService`, used by Tasks 4/6/7):

```php
private function resolveItem(int|string $ref): InventoryItem
```

accepting an integer id **or** a `code` string (spec §2.6), 422 when neither resolves.

- `createRequest(array $data, int $branchId, int $employeeId)` — `targetBranchId` must equal
  the caller's branch (403 otherwise). Accepts `itemId` or `itemTitle` (§3.4). Generates
  `code = 'REQ-'.$id` after insert. Returns the model. **201.**
- `updateRequest(int $id, array $data, int $branchId)` — caller must be the target branch;
  **409** unless `status === 'pending'`, with the contract's Arabic message.
- `cancelRequest(int $id, int $branchId)` — same guards; sets `status = 'cancelled'` and
  soft-deletes. **200.**
- `actionRequest(int $id, array $data, int $branchId, int $employeeId)` — caller must be the
  **source** branch; 409 unless pending. On `approve`: set `approved_qty`
  (default `requested_qty`), `status`, `actioned_by/at`, and create a `pending` shipment with
  one line, `transfer_type` derived from the branches' `is_main_warehouse` flags, in the
  same transaction (spec §4.3). Response carries `shipmentId`. On `reject`: require
  `rejectionReason`, store it, create nothing.

Routes:

```php
Route::post('/inventory/requests', [InventoryController::class, 'storeRequest']);
Route::put('/inventory/requests/{id}/action', [InventoryController::class, 'actionRequest']);
Route::put('/inventory/requests/{id}', [InventoryController::class, 'updateRequest']);
Route::delete('/inventory/requests/{id}', [InventoryController::class, 'cancelRequest']);
```

**Order matters:** `/{id}/action` is registered before `/{id}` so the literal segment wins.

**Tests:** the happy path for each; 409 on editing/cancelling/actioning a non-pending
request; 403 for a foreign branch on each of the four with **nothing written**; approval
creates exactly one shipment with one correctly-quantified line; rejection creates none;
an unresolvable `itemTitle` → 422.

---

## Task 5 — `ShipmentService` (endpoints 7–9)

**Files:** `app/Interfaces/Accountant/ShipmentServiceInterface.php`,
`app/Services/Accountant/ShipmentService.php`,
`app/Http/Controllers/Api/Accountant/ShipmentController.php`,
`app/Http/Requests/Accountant/{StoreShipmentRequest,UpdateShipmentStatusRequest}.php`,
`app/Http/Resources/Accountant/ShipmentResource.php`, routes,
`tests/Unit/Services/Accountant/ShipmentLifecycleTest.php`,
`tests/Feature/Accountant/ShipmentEndpointsTest.php`.

Injects `InventoryMovementService` and `TreasuryServiceInterface`.

- `list(array $filters, int $perPage = 15): LengthAwarePaginator` — filters `status` and
  `branchId` (matching **either** source or target). Ordered newest first.
- `create(array $data, int $branchId, int $employeeId): Shipment` — source is the caller's
  branch; target from `targetBranchId`; `transfer_type` derived; optional `items[]` lines
  (`itemId`, `quantity`), each freezing `unit_cost_usd` from the catalogue;
  `items_value_usd` recomputed from the lines; `code = 'SHP-'.$id`. **201.**
- `updateStatus(int $id, string $newStatus, int $branchId, int $employeeId): Shipment` —
  the ladder and side effects of spec §4.2, all inside one `DB::transaction`, locks in the
  order `stock → shipment → treasury`.

`ShipmentResource` returns `totalAmountUSD` as the computed sum (spec §3.5), and
`sourceBranchName` / `targetBranchName` per contract.

Routes:

```php
Route::get('/shipments', [ShipmentController::class, 'index']);
Route::post('/shipments', [ShipmentController::class, 'store']);
Route::put('/shipments/{id}/status', [ShipmentController::class, 'updateStatus']);
```

**Tests**

- full ladder pending → in_transit → delivered: source stock falls, target stock rises,
  four adjustment rows exist with a consistent `quantity_after` chain
- backwards transition → **400**, row unchanged
- `delivered` is terminal → 400
- cancel from `in_transit` returns stock to source
- dispatch exceeding available stock → 422, **nothing written**
- dispatch with `shipping_fee_usd > 0` books exactly one `expense`
  `main_treasury_logs` row, category `shipping`, at the **source** branch, and stores its id
  on the shipment
- dispatch with a fee and **no exchange rate set** → the documented failure, and the
  shipment stays `pending` with no stock moved
- a foreign branch attempting each transition → 403, nothing written

---

## Task 6 — Adjustments & reconciliation (endpoints 10–12)

**Files:** `InventoryService` (+bodies), `StoreInventoryAdjustmentRequest`,
`ApplyReconciliationRequest`, `InventoryDiscrepancyResource`, controller, routes, tests.

- `adjust(array $data, int $branchId, int $employeeId): InventoryAdjustment` — `branchId` in
  the body must equal the caller's branch (403). `type` restricted to `damage|loss|correction`
  — the machine-generated types are not client-settable. Delegates to
  `InventoryMovementService::apply()`. Response returns `newStockLevel` per contract.
- `reconciliation(int $branchId): Collection` — `inventory_physical_counts` where
  `applied_at IS NULL`, joined to the item, returning `itemId`, `itemName`, `systemStock`,
  `physicalStock`, `discrepancyQty` (= counted − system).
- `applyReconciliation(array $data, int $branchId, int $employeeId): int` — spec §2.7.
  Upserts an `inventory_physical_counts` row per item, snapshotting `system_qty` from live
  stock. If `apply` (default **true**), immediately creates a `reconciliation` movement for
  each non-zero difference **computed against live stock inside the lock**, then stamps
  `applied_at`/`applied_by`. Returns the count of adjusted items.

The `apply` default must be `true` — the contract body never sends the key, and the
contract's success example reports `adjustedItemsCount: 1`, i.e. it applied.

Routes:

```php
Route::post('/inventory/adjustments', [InventoryController::class, 'adjust']);
Route::get('/inventory/reconciliation', [InventoryController::class, 'reconciliation']);
Route::post('/inventory/reconciliation/apply', [InventoryController::class, 'applyReconciliation']);
```

Register `/inventory/reconciliation/apply` **before** `/inventory/reconciliation` is not
required (different methods), but keep the literal-first habit.

**Tests:** an adjustment of −5 moves stock and writes one ledger row; an adjustment driving
stock negative → 422 with nothing written; a client-supplied `type` of `shipment_out` → 422;
`apply: false` records a count that then shows in GET; the default apply path moves stock,
stamps `applied_at`, and GET is then empty; a foreign branch → 403 with nothing written.

---

## Task 7 — Student deliverables (endpoint 13)

**Files:** `InventoryService::claimDeliverable()`, `ClaimDeliverableRequest`,
`StudentDeliverableResource`, controller method, route,
`tests/Unit/Services/Accountant/DeliverableClaimGateTest.php`.

`InventoryService` injects `StudentFinanceServiceInterface`.

```php
public function claimDeliverable(int $studentId, array $data, int $branchId, int $employeeId): StudentDeliverable
```

1. `branchId` in the body must equal the caller's branch — 403.
2. Student must exist — 404.
3. **Arrears gate:** `StudentFinanceServiceInterface::outstandingFor($studentId)`. Any
   positive balance → **403** with the contract's message
   `"الطالب محظور بسبب متأخرات مالية"`. Do **not** re-derive debt from
   `total_price - paid`; Phase 1 shipped that bug and a student owing only a fine collected
   a certificate.
4. Inside one transaction: `InventoryMovementService::apply(..., STUDENT_CLAIM, -quantity)`,
   then the `student_deliverables` row linked to the adjustment, freezing `unit_price_usd`
   from the catalogue and setting `due_back_at` only when `is_returnable`.
5. Response carries `claimedAt` and `remainingStock` per contract.

Route: `Route::post('/students/{id}/deliverables/claim', [InventoryController::class, 'claimDeliverable']);`

**Tests:** a clear student claims and stock falls by the quantity; a student owing **only a
fine** is blocked 403 with nothing written; a student owing only fees is blocked; a claim
exceeding stock → 422 nothing written; a returnable item sets `due_back_at`, a
non-returnable one leaves it null; `activeLoansCount` on `GET /inventory/branch/{id}` then
reflects the open loan.

---

## Task 8 — Decorators, cache, bindings

**Files:**
`app/Decorators/Accountant/InventoryService/{Cached,Logged}InventoryService.php`,
`app/Decorators/Accountant/ShipmentService/{Cached,Logged}ShipmentService.php`,
`app/Providers/AppServiceProvider.php`,
`tests/Unit/Services/Accountant/InventoryCacheTest.php`.

Copy the shape of `Cached/LoggedTreasuryService` — including its `bump()` helper verbatim
(spec §5.1, ground rule 8). Read methods cache; every write method calls through and bumps
`inventory_version`.

Keys, exactly as the spec lists them, **each carrying its branch**. Page from
`request()->integer('page', 1)`.

`CachedShipmentService` bumps the **same** `inventory_version` counter — one counter for the
subsystem, deliberately.

Bind both as `Logged(Cached(Base))` in the Accountant block of
`AppServiceProvider::register()`.

**Tests:** a read is served from cache on the second call (assert one query, or assert via
`Cache::spy()`); **every** write method orphans the cache; branch A's cached read is not
served to branch B — parameterised over both services, so a future method cannot quietly
skip the bump.

---

## Task 9 — ERD

Update `/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current/Management - komy- v2 - Copy.drawio`.

1. **Back the file up first** (`.drawio.bak-phase2`), as in Phase 1.
2. Add `is_main_warehouse:boolean` to the existing `Branches` table shape (9 → 10 rows) and
   grow its height accordingly.
3. Add the 8 new tables as a band **below** the Phase 1 finance cluster (Phase 1 used
   `y=-820`; place this band clear of it), fill `#f8cecc`, stroke `#b85450`, matching the
   finance cluster.
4. Verify programmatically before finishing: XML parses, **0 duplicate cell ids**, **0
   geometry overlaps**, table count **257 → 265**.
5. FK **edges are not drawn** — columns carry their markers only. State this in the report.

---

## Task 10 — Coverage, both drivers, final verification

1. Extend `tests/Feature/Accountant/AccountantRouteCoverageTest.php` with all 13 new routes
   (45 accountant routes total).
2. Extend `tests/Feature/Accountant/AccountantSchemaTest.php` with the 8 new tables and
   `branches.is_main_warehouse`.
3. Regenerate the Postman collection from `php artisan route:list --json`, as Phase 1 did —
   generated, not transcribed.
4. Run the **full** suite on **both** drivers and paste real output:
   ```
   docker compose exec -T laravel.test php artisan test
   docker compose exec -T laravel.test env DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --exclude-group=future
   ```
   Phase 1 finished at **389 passing**. Report the new number and confirm **zero new
   failures on either driver**.
5. `./vendor/bin/pint` on the touched paths **only**.
6. Append any gap found during implementation to
   `docs/superpowers/specs/2026-08-15-accountant-api-open-items.md` — that file is the
   committed record of known gaps, and the shipping-fee reversal (spec §2.5) already
   belongs there.
