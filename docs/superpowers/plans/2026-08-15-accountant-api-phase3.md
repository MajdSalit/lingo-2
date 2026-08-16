# Accountant API — Phase 3 Implementation Plan (Courses, Audit, Tasks, Backups)

**Design:** [Phase 3 spec](../specs/2026-08-15-accountant-api-phase3-courses-system-design.md)
**Branch:** `feature/accountant-api`
**Scope:** 9 endpoints (45 → 54 routes), 6 new tables, 1 new column, 3 decorated services
plus 2 undecorated ones. Closes the collection.

---

## Ground rules for every task

Carried from Phases 1 and 2. Each one is a bug this project actually shipped.

1. **No PHP on the host.** Everything via
   `docker compose exec -T laravel.test php artisan …`.
2. **Octane caches compiled code.** After editing PHP: `docker compose restart laravel.test`,
   **then** `… php artisan cache:clear`. That order.
3. **One test-running agent at a time** — the MySQL `testing` schema is shared.
4. **CI runs SQLite.** No MySQL-only SQL. `lockForUpdate()` is a no-op there.
5. **Never `whereBetween` a date/datetime column against plain strings** — it drops the
   window's closing day. Bit this project four times.
6. **Cache keys always carry the branch**; bump with `Cache::add($k,1,3600)` *then*
   `Cache::increment($k)` inside `DB::afterCommit()`.
7. **`pint` only on files you edited.** Never `pint app`, never `routes/api.php`, never
   anything matching `Secretary` — that code belongs to a teammate, formatting included.
8. **Register every new service in `AppServiceProvider::register()`.** An unregistered
   interface fails to resolve at runtime.
9. **Octane statefulness**: never cache `request()`-derived values (notably
   `request()->ip()`) on a service instance — read them at call time.
10. **The 10 failing tests are pre-existing** and predate all three phases. Diff failure
    *names*, never counts — the pass count moves with every task, so only the names are
    evidence. The live baseline is in the SDD ledger, not here; this line went stale twice.

---

## Task 1 — Schema, enums, models, seeders

Migrations dated `2026_08_15_3000xx`:

| File | Table |
|---|---|
| `..._300001_add_capacity_to_courses_table.php` | modifies `courses` (§3.1) |
| `..._300002_create_course_batches_table.php` | §3.2 |
| `..._300003_create_course_batch_sessions_table.php` | §3.3 |
| `..._300004_create_audit_logs_table.php` | §3.4 |
| `..._300005_create_staff_notifications_table.php` | §3.5 |
| `..._300006_create_staff_tasks_table.php` | §3.6 |
| `..._300007_create_database_backups_table.php` | §3.7 |

Column lists in the spec are normative. `audit_logs` has **`created_at` only** — use
`$table->timestamp('created_at')->useCurrent()`, not `timestamps()`; a log line is never
updated. `ip_address` is `string(45)`.

Enums (`app/Enums/`), each with the `values()` helper matching `TreasuryCategory`:
`BatchStatus`, `TaskStatus`, `TaskPriority`, `StaffNotificationType`, `BackupStatus`,
`AuditAction` (the fixed list in spec §2.3).

Models: `CourseBatch`, `CourseBatchSession`, `AuditLog`, `StaffNotification`, `StaffTask`,
`DatabaseBackup`.

- **No `BelongsToBranch` on any of them** — Phase 2's §2.2 reasoning applies unchanged;
  branch predicates are written by hand.
- `AuditLog` sets `public $timestamps = false` with `const UPDATED_AT = null` handling, or
  equivalent — it must never try to write `updated_at`.
- `$fillable` must list every column a service writes.
- `CourseBatch` casts `schedule_days` to `array`.
- Soft deletes: `CourseBatch`, `StaffTask` only.
- Relations both ways for everything the services traverse, and `Course::batches()`.

Seeders: `StaffTaskSeeder` (spec §2.5 — the only workflow table seeded, because no endpoint
in scope creates one) and `CourseBatchSeeder`. Register after `CourseSeeder` and
`EmployeeSeeder`. Do **not** seed `audit_logs`, `staff_notifications` or `database_backups` —
those are write paths under test.

`tests/Feature/Seeders/ContentDataSeedingTest` asserts no table is left empty; add the three
unseeded ones to its `$skip` list with a comment, as Phase 2 did.

**Verify:** `migrate:fresh --seed` on MySQL, `migrate` on SQLite, then the full suite.

---

## Task 2 — `AuditLogger` and `SystemService::auditLogs()` (endpoint 4)

`app/Services/Accountant/AuditLogger.php` — **undecorated, no interface**, like
`InventoryMovementService`.

```php
public function record(string $action, string $entityName, ?string $entityId = null, array $metadata = []): ?AuditLog
```

**Nullable return**, settled in Task 2: "never throws" and "always returns a model" are
mutually exclusive — a swallowed failure has no row to hand back. **Task 3 must not
dereference the result without a null check.**

- resolves actor from `auth()->user()` and their `employee` (both nullable — a console
  caller has neither)
- `ip_address` from `request()->ip()` **at call time** (ground rule 9)
- bumps `audit_version` itself (spec §5): it is undecorated, so no Cached layer will do it
- **never throws into its caller.** An audit write that fails must not roll back the money
  operation it was describing. Catch, log to the file channel, continue — and test that.
  **Catch `\Throwable`, not `\Exception`.** Verified during Task 1: an action outside the
  `AuditAction` enum throws `ValueError`, which is an `Error`, not an `Exception` — so a
  `catch (\Exception)` guard lets exactly the most likely failure escape into the money
  path it was supposed to protect.

Then `SystemServiceInterface` + `SystemService::auditLogs(array $filters, int $perPage)`,
filtering `userId` and `action`, branch-scoped per §4.1, newest first. Controller, resource,
route, and the decorators (`Cached`/`Logged`) + binding.

**Tests:** a record carries actor/ip/action; a failing write does not break the caller;
filters work; branch scoping holds; the append-only property (no update/delete path).

---

## Task 3 — Wire the audit calls into the existing services

Add `AuditLogger` to the constructors of `TreasuryService`, `StudentFinanceService`,
`AccountantPayrollService`, `InventoryService`, `ShipmentService`, `UserService`, and call
`record()` at each operation in spec §2.3's table.

**These are Phase 1 and Phase 2 files that are already green — do not change their
behaviour.** Add the call, nothing else. If a signature must change, say so in the report.

**Write the list-matching test** (spec §6 case 5): a test that asserts every action in
`AuditAction` is actually emitted by the codebase, so an operation added later without an
audit call fails. Reflection or a grep over the service files, your choice — say which.

**Verify:** the full suite must still pass. This task touches the money path; a regression
here is worse than the feature.

---

## Task 4 — `CourseBatchService` (endpoints 1–3)

Interface, service, controller, FormRequests (`StoreCourseBatchRequest`), resources, routes,
decorators, binding.

- `courses(int $branchId): array` — spec §2.2. Occupancy **excludes** courses with a null or
  zero capacity from the average; do not divide by zero and do not count them as 0%.
- `createBatch(array $data, int $branchId, int $employeeId): CourseBatch` — spec §4.2, all
  five steps in **one explicit `DB::transaction()`**. Note the guard is inert under test
  (`RefreshDatabase` already holds a transaction), so write it from the call site.
  - resolve course by id or code, instructor by `instructorId` **or** `instructorName`
  - reject an empty or invalid `scheduleDays` — an empty schedule generates nothing and
    would report success. **Do not validate against `App\Enums\DayOfWeek`**: the contract
    sends `SUN`/`TUE`/`THU` and that enum holds `'Monday'`-style names, so reusing it would
    reject every valid payload. `CourseBatchSeeder` already carries the code → Carbon
    `dayOfWeek` map; reuse or lift that.
  - note `lesson_plans.plan_date` is a **string** column, not a date. Any comparison on it
    is a string comparison — a live instance of ground rule 5. Write `Y-m-d`.
  - generation skips `holidays` (branch-scoped rows **and** institute-wide `NULL` ones)
  - each session gets its `lesson_plans` row, linked
- `contractPdf(int $courseId): array` — stubbed exactly like
  `FinancialReportService::export()`, carrying the same `TO-DO` comment block. Copy that
  shape; do not invent a new one.

**Tests:** the generation cases are the heart of this task — exact session count, correct
weekdays, holidays skipped, `sequence` contiguous from 1, and a mid-generation failure
leaving no batch, no sessions and no lesson plans.

---

## Task 5 — `StaffFeedService` (endpoints 5–7) and notification generation

Interface, service, controller, FormRequest, resources, routes, decorators, binding.

- `notifications(int $branchId, int $perPage)` — newest first, unread first.
- `tasks(array $filters, int $branchId, int $perPage)` — `senderName` is built from the
  employee's user (**`User` has no `name` column** — first/middle/last only; build it
  explicitly, this is a documented project gotcha), `senderRole` from `roles` via
  `role_user`.
- `updateTaskStatus(int $id, string $status, int $branchId)` — 403 for a foreign branch with
  nothing written; stamp `completed_at` on `completed`.

Then generation (spec §2.4), the part that makes the feed real:

- **`low_stock`** in `InventoryMovementService`: fire only when the movement **crosses** the
  threshold — previous quantity above `min_quantity`, new quantity at or below it. Not on
  every movement while a shelf sits low.
- **`unpaid_student`** in `InventoryService::claimDeliverable()` when the arrears gate
  refuses.
- Both written **after** the transaction that caused them, so a rolled-back movement leaves
  no notification about a shelf that never moved.

**Tests:** the crossing-not-state case and the rolled-back case are the two that matter.

---

## Task 6 — `SystemBackupService` (endpoints 8–9)

`app/Services/Accountant/SystemBackupService.php` — undecorated (spec §5: backups are not
cached).

- `create(?int $employeeId): DatabaseBackup` — spec §2.6. Pure PHP, no shelling out:
  one technique must cover both engines — CI runs
  SQLite, production runs MySQL, and two shell-out paths would mean the tested one is not the
  shipped one. (An earlier draft said the binaries were absent from the container; they are
  not — see spec §2.6.) Enumerate tables from
  the schema, read rows in chunks (do not load a table into memory), emit `INSERT`
  statements to the `local` disk.
  - the file header must state it is **data-only, no schema/triggers/views**, and that
    restoring means `migrate:fresh` then import. `main_treasury_logs` carries the
    `prevent_treasury_logs_deletion` trigger, which this dump does not contain.
  - record the row **first** as `pending`, then update to `completed`/`failed`. A crash
    mid-dump must leave evidence.
  - `code = 'BK-'.date('Ymd').'-'.sequence`
- `index(int $perPage)` — institute-wide, newest first.

**Tests:** a dump is written and contains rows from a known table; the header is present;
a failure is recorded with its error and `status = failed`; the row is written before the
work starts. Must pass on **both** drivers — that is the point of the pure-PHP approach.

---

## Task 7 — ERD

`/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current/Management - komy- v2 - Copy.drawio`

1. **Back up first**, matching the existing `.bak-YYYYMMDD-HHMMSS` naming.
2. Add `capacity:integer` to the existing `Courses` shape, growing its height by one row —
   using the same cell type Phase 2 used for `branches.is_main_warehouse`.
3. Add the 6 new tables as a band clear of everything. The Phase 2 band occupies
   y −1500..−930; nothing else sits above y −820. Place the new band clear of both and
   verify it.
4. Match the **Phase 1/2 band style** — that is `#e1d5e7`/`#9673a6` (purple). It is *not*
   `#f8cecc`, which the file's own legend defines as "Fixed tables".
5. **Edges are not drawn.**
6. Verify programmatically and paste output: XML parses, 0 duplicate cell ids, 0 geometry
   overlaps, table shapes **70 → 76**, all 6 present, `Courses` contains `capacity`.
   Count `shape=table;` cells specifically — a loose `shape=table` grep also matches
   `tableRow` children and inflates the number.

---

## Task 8 — Coverage, both drivers, final verification

1. Extend `AccountantSchemaTest` with the 6 new tables and `courses.capacity`. Assert the
   composite unique on `course_batch_sessions` **behaviourally** (insert the duplicate,
   require the refusal), as Phase 2 did.
2. Extend `AccountantRouteCoverageTest`: `PHASE_3_ROUTES` (9), total **54**, and
   `NOT_YET_DECORATED` back to empty once Tasks 2/4/5 have bound their decorators.
3. Regenerate the Postman collection with the checked-in generator:
   ```
   docker compose exec -T laravel.test bash -c \
     'php /var/www/html/docs/postman/generate-accountant-collection.php > /tmp/collection.json'
   docker compose exec -T laravel.test cat /tmp/collection.json \
     > docs/postman/6-Accountant.postman_collection.json
   ```
   **Two steps on purpose.** An earlier draft of this line redirected straight into the
   collection file, which TRUNCATES IT ON THE HOST before the container opens it — and the
   script's first act is to read it, so the run dies on `json_decode('')` and the collection
   is gone. It happened during Task 8 and was restored from git.
   It is idempotent and carries existing requests through byte-identically. Verify the count
   and paste it.
4. Append a **Phase 3** section to `docs/superpowers/specs/2026-08-15-accountant-api-open-items.md`,
   continuing the gap numbering (Phase 2 ended at 9): the WebSocket, the absent `POST /tasks`,
   the data-only backup, the still-stubbed contract PDF.
5. Full suite on **both** drivers, plus `migrate:fresh --seed` on MySQL and `migrate` on
   SQLite. Paste real output. Confirm the 10 pre-existing failures **by name**.
6. `pint` on touched paths only.
