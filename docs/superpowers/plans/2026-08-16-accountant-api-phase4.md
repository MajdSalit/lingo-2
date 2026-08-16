# Accountant API — Phase 4 Implementation Plan (v4 Gap Analysis)

**Design:** [Phase 4 spec](../specs/2026-08-16-accountant-api-phase4-gap-analysis-design.md)
**Branch:** `feature/accountant-api`
**Scope:** 27 endpoints (54 → **80** routes — endpoint 22 is a query parameter on an
existing route, not a new one), 5 new tables, 4 new columns, 2 new services, 7 extended.

**Unit tests are skipped this phase by owner instruction.** Route-coverage and schema
assertions are still written, and the full suite still runs on both drivers after every task.

---

## Ground rules

Carried from Phases 1–3. Each is a bug this project shipped.

1. **No PHP on the host** — `docker compose exec -T laravel.test php artisan …`.
2. **Octane caches compiled code.** After editing PHP: `docker compose restart laravel.test`,
   **then** `… php artisan cache:clear`. That order.
3. **One test-running agent at a time** — the MySQL `testing` schema is shared.
4. **CI runs SQLite.** No MySQL-only SQL. `lockForUpdate()` is a no-op there.
5. **All stock movement goes through `InventoryMovementService`**; it owns the lock order
   (`inventory_item_id` asc, then `branch_id`). No caller sorts for itself.
6. **All money movement goes through `TreasuryService::record()`** — never write
   `main_treasury_logs` directly. It holds the rate guard, the negative guard and the lock.
7. **Never `whereBetween` a date/datetime against plain strings** — it drops the closing day.
8. **Cache keys carry the branch**; bump with `Cache::add($k,1,3600)` *then*
   `Cache::increment($k)` inside `DB::afterCommit()`.
9. **`DB::transaction()` guards are inert under test** (`RefreshDatabase` holds one already).
   A missing wrapper still passes. Write them from the call site.
10. **`AuditLogger::record()` returns `?AuditLog`** — never dereference without a null check.
    Nothing that can throw or query may go in a `metadata` argument.
11. **`pint` only on files you edited.** Never `pint app`, never `routes/api.php`, never
    anything matching `Secretary`.
12. **Extending an interface means extending BOTH its decorators.** A missing decorator
    method is fatal at resolve time.
13. **Baseline: MySQL `670 passed, 1 skipped, 0 failed`; SQLite `667 passed, 2 skipped,
    0 failed`.** Zero failures is the standard now — any failure is yours.

---

## Task 1 — Schema, enums, models, seeders

Migrations dated `2026_08_16_4000xx`:

| File | Table |
|---|---|
| `..._400001_add_v4_columns.php` | `staff_notifications.target_role`, `staff_tasks.recipient_name`+`recipient_role`, `student_fines.paid_at` (§3.1) |
| `..._400002_create_inventory_operations_table.php` | §3.2 |
| `..._400003_create_registration_receipts_table.php` | §3.3 |
| `..._400004_create_payroll_periods_table.php` | §3.4 |
| `..._400005_create_dashboard_activity_dismissals_table.php` | §3.5 |
| `..._400006_create_shipment_receipt_confirmations_table.php` | §3.6 |

Spec §3 column lists are normative. Money is `decimal(15,2)`, **never** `float()`.

Enums: `PayrollApprovalStatus` (the seven states of §2.6), `InventoryTxType`,
`RecipientCategory`, `RegistrationReceiptStatus` — each with the `values()` helper matching
`TreasuryCategory`. Extend `AuditAction` with the nine cases in §4.3.

Models: `InventoryOperation`, `RegistrationReceipt`, `PayrollPeriod`,
`DashboardActivityDismissal`, `ShipmentReceiptConfirmation`.
- **No `BelongsToBranch`** on any of them.
- `$fillable` lists every column a service writes.
- SoftDeletes on `RegistrationReceipt` only.
- Relations both ways for anything the services traverse.

Seeders: `RegistrationReceiptSeeder` and `PayrollPeriodSeeder` only — the read endpoints need
rows. Do **not** seed `inventory_operations`, `dashboard_activity_dismissals` or
`shipment_receipt_confirmations`; those are write paths. Add all three to
`ContentDataSeedingTest`'s `$skip` list with a comment, as Phases 2 and 3 did.

**Verify:** `migrate:fresh --seed` on MySQL, `migrate` on SQLite, full suite both drivers.

---

## Task 2 — Inventory additions (endpoints 1–4)

`InventoryService` + interface + **both decorators**, controller, FormRequests, resources,
routes.

- `addStockItem(array $data, int $branchId, int $employeeId)` — creates the catalogue row
  **and** its `inventory_stocks` row at the target location in one transaction. Endpoint 2
  resolves the main warehouse via `branches.is_main_warehouse`. Opening stock is a
  `correction` movement through `InventoryMovementService`, not a direct write.
- `dispense(...)` — spec §2.4. One transaction: stock movement → `inventory_operations` row →
  if a payment is present, `TreasuryService::record()` and store the log id. **409** with the
  contract's Arabic message when quantity exceeds stock. `sypOld` non-zero → **422** (§2.2).
  Resolve `academic_id` to a `students` row when it matches; store the free text regardless.
- `operations(int $branchId, array $filters, int $perPage)` — `type` and `search` filters,
  newest first.

Bumps `inventory_version` **and** `treasury_version` (§5). Emits
`AuditAction::DISPENSE_INVENTORY`.

Route count → **58**.

---

## Task 3 — Student financials & registration receipts (endpoints 6–10)

`StudentFinanceService` extensions + new **`RegistrationReceiptService`** (interface, service,
both decorators, binding), controllers, FormRequests, resources, routes.

- `summary(int $branchId)` — totals from `student_course` and `student_fines`. Reuse
  `REMAINING_SQL`; do **not** re-derive debt.
- `fines(array $filters, int $branchId, int $perPage)` — `status` (`all|paid|unpaid`) and
  `search`. `status` is derived from `amount` vs `paid_amount`, not stored.
- `payFine(int $fineId, array $data, int $branchId, int $employeeId)` — allocates to **that
  fine specifically**, writes the treasury voucher, stamps `paid_at`. Take locks in the
  canonical order: **enrolment → fines → treasury**.
- `RegistrationReceiptService::index()` / `collect()` — §2.5. Collection is **strict-match**:
  anything other than `required_now_usd` exactly is **400** with the contract's message.

Bumps `student_finance_version`, `registration_version`, `treasury_version`.
Emits `PAY_FINE`, `COLLECT_RECEIPT`. Route count → **63**.

---

## Task 4 — Treasury verify + payroll workflow (endpoints 11–18)

- `TreasuryService::verifyClosure(float $countedUsd, int $branchId)` — read-only. Returns
  system balance, counted, `result` (`matched|mismatched`) and the difference. Writes nothing.
- `AccountantPayrollService` gains the seven state-machine methods of §2.6 plus record edit
  and pay, backed by `payroll_periods`.
  - `payRecord()` **409s unless the period is `funds_received`**, with the contract's message.
    This is the rule the whole table exists for.
  - Record ids are prefixed `EMP-{id}` / `TCH-{id}` (§2.7); a bare integer is **422**.
  - `updateRecord()` refuses once the period is approved — "قبل الاعتماد فقط".
  - Paying a record writes an **expense** voucher through `TreasuryService::record()`.
- Illegal state transitions answer **409**, in the shape Phase 2's shipment ladder uses.

Bumps `payroll_period_version` + `treasury_version`. Emits `APPROVE_PAYROLL`,
`REJECT_PAYROLL`, `PAY_PAYROLL_RECORD`. Route count → **71**.

---

## Task 5 — Feed, reports, shipment receipt (endpoints 5, 19–24)

- `StaffFeedService`: `markNotificationRead()`, `createNotification()` (targets a role via the
  new `target_role`), `createTask()`, and `tasks()` extended with `direction=incoming|sent`
  (default `incoming`, preserving Phase 3 behaviour).
  **`User` has no `name` column** — build full names from first/middle/last.
- `FinancialReportService`: `revenueSources()` and `monthlyBreakdown(int $months)`, both
  aggregating `main_treasury_logs` by `category` / by month. Month boundaries with
  `>= startOfMonth` / `<= endOfMonth` on a datetime column — ground rule 7.
- `ShipmentService::confirmReceipt()` — §2.10. Resolves `tracking_no` to a shipment when it
  matches, stores the free text when it does not, and **does not** flip the shipment status.

Emits `CREATE_TASK`, `SEND_NOTIFICATION`, `CONFIRM_SHIPMENT_RECEIPT`. Route count → **77**
(six new routes: `direction=sent` is a query parameter on the existing `GET /tasks`).

---

## Task 6 — Dashboard (endpoints 25–27)

New **`DashboardService`** (interface, service, both decorators, binding), controller,
resources, routes.

- `overview(int $branchId, string $timeframe)` — §2.9. Reproduce the contract's
  **pre-formatted strings** (`"$128,500"`, `"+12.4%"`) *and* supply the numeric values under
  `*_syp_new` keys alongside.
- `activities(int $branchId, array $filters)` — reads `audit_logs`, **excluding** rows this
  employee has dismissed. Relative time (`منذ 10 دقائق`) rendered server-side per the mock.
- `dismissActivity(int $auditLogId, int $employeeId)` — inserts a
  `dashboard_activity_dismissals` row. **Never deletes an audit line** (§2.8).

Route count → **80** (final).

---

## Task 7 — ERD

`/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current/Management - komy- v2 - Copy.drawio`

1. **Back up first**, `.bak-YYYYMMDD-HHMMSS`.
2. Add the 4 new columns to `staff_notifications`, `staff_tasks` and `student_fines`, growing
   each shape's height — using the **`partialRectangle`** cell type the previous bands used,
   not `shape=tableRow`.
3. Add the 5 new tables as a band clear of everything (Phase 3's band is y −2200..−1750).
4. Fill `#e1d5e7`, stroke `#9673a6` — matching every previous band. **Not** `#f8cecc`, which
   the file's legend defines as "Fixed tables".
5. **Edges not drawn.**
6. Verify programmatically and paste output: XML parses, 0 duplicate ids, 0 overlaps, table
   shapes **76 → 81**, all 5 present, the 4 columns present. Count `shape=table;` **with the
   semicolon** — a loose match also catches `tableRow` children.

---

## Task 8 — Coverage, Postman, both drivers

1. `AccountantSchemaTest` — the 5 new tables, the 4 new columns, and the composite unique on
   `payroll_periods` asserted **behaviourally** (insert the duplicate, require the refusal).
2. `AccountantRouteCoverageTest` — `PHASE_4_ROUTES` (**26** URIs for 27 endpoints), total
   **80**, `NOT_YET_DECORATED` empty.
3. Regenerate the Postman collection **with the two-step form** — redirecting straight into
   the file truncates it on the host before the container reads it and destroys it:
   ```
   docker compose exec -T laravel.test bash -c \
     'php /var/www/html/docs/postman/generate-accountant-collection.php > /tmp/collection.json'
   docker compose exec -T laravel.test cat /tmp/collection.json \
     > docs/postman/6-Accountant.postman_collection.json
   ```
   Fix the *generator* if it chokes on a new request shape; never hand-edit the JSON.
4. Append a **Phase 4** section to `docs/superpowers/specs/2026-08-15-accountant-api-open-items.md`,
   continuing the numbering (Phase 3 ended at 16). Must cover: the manager-only endpoints
   being ungated (§6 — the headline), the two inferred dashboard shapes (§2.9), and **§8's
   five untested behaviours**.
5. Full suite both drivers + `migrate:fresh --seed`. Paste real output. **Zero failures.**
6. `pint` on touched paths only.
