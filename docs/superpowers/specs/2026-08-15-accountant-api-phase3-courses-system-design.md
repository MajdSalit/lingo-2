# Accountant Role API — Phase 3 Design: Courses, Batches, Audit, Tasks, Backups

**Date:** 2026-08-15
**Source contract:** Postman collection *"Academy & Finance Management System API - v3"*, folder
**`5. الكورسات والشعب الدراسية`** (3 requests) and the 7 unbuilt requests of folder
**`7. التقارير، المستخدمون، الإشعارات، والنظام`**.
**Predecessors:** [Phase 1](2026-08-13-accountant-role-api-phase1-design.md) (32 endpoints),
[Phase 2](2026-08-15-accountant-api-phase2-inventory-shipping-design.md) (13 endpoints)
**Status:** approved design, pending implementation plan

This closes the collection. **9 HTTP endpoints + 1 documented-only WebSocket = 45 → 54 routes.**

---

## 1. What is actually missing

| Contract | Backing today |
|---|---|
| `GET /courses` | `courses` exists; **no capacity column**, no occupancy anywhere |
| `POST /courses/batches` | **nothing.** No cohort concept at all |
| `GET /courses/{id}/contract-pdf` | `courses.contract` holds text; no renderer |
| `GET /system/audit-logs` | **nothing** |
| `GET /notifications` | `student_alerts` exists but is *student*-facing; no staff feed |
| `GET /tasks`, `PUT /tasks/{id}/status` | **nothing** |
| `POST`/`GET /system/backups` | **nothing** |
| `WS /ws/notifications` | not an HTTP endpoint; the contract marks it "Visual only" |

**6 new tables, 1 new column.**

---

## 2. Cross-cutting decisions

### 2.1 A batch is a cohort; the schema has no cohort

This is the substantive modelling problem of the phase. The existing session model is
**per-student, not per-class**: `lesson_plans` is `(teacher_id, plan_date)`, and
`student_session_reservations` hangs an individual student's booking off one of those. A
شعبة — twenty students, one instructor, Sun/Tue/Thu, twenty-four sessions — has nowhere to
live.

**Decision:** two tables.

- `course_batches` is the cohort itself.
- `course_batch_sessions` is the **generated schedule**, one row per session, carrying a
  `sequence` (1..N) and a `session_date`.

The contract's success message is `تم توليد جدول الجلسات بنجاح` — "the session schedule was
generated successfully" — so generation is the endpoint's actual work, not a side effect.

Generation walks forward from `start_date`, emitting a session on each weekday in
`scheduleDays` until `totalSessions` rows exist, and **skips `holidays`** (a real table,
branch-scoped with an institute-wide `NULL` branch). A course that would have ended on a
public holiday runs one day longer instead of silently losing a session.

Each generated session also gets a `lesson_plans` row for the instructor, linked from
`course_batch_sessions.lesson_plan_id`, so the existing reservation machinery keeps working
unchanged. That is the whole reason to link rather than invent a parallel session table.

**Rejected:** putting the schedule only in `lesson_plans`. It has no course, no branch and
no capacity, so two batches taught by one teacher on the same day are indistinguishable.

### 2.2 Occupancy needs a capacity, and capacity belongs to the course

`GET /courses` reports `capacity`, `enrolled` and an `averageOccupancyRate`.

**The average is branch-scoped, not institute-wide** — an earlier draft of this line said
otherwise and contradicted §4.1. §4.1's table is the scoping authority, and §5's cache key
carries the branch, which would be pointless for a figure identical everywhere. A batch carries `max_capacity`, but the course endpoint reports per
*course*, and a course with no batches yet must still answer.

**Decision:** `courses` gains `capacity` (unsigned int, nullable) — the default cohort size.
`enrolled` counts live `student_course` rows, where **live means `withdrawn_at IS NULL`** —
`FinancialReportService::enrolments()`'s definition verbatim, so occupancy cannot drift from
the receivables report. Consequence, accepted: a *completed* enrolment still counts as
occupying a seat until it is withdrawn. Occupancy is `enrolled / capacity`, and a
course with a null or zero capacity is **excluded from the average** rather than counted as
0% or crashing on divide-by-zero. A course nobody has sized should not drag the institute's
occupancy figure down.

`totalExpectedRevenueSYPNew` is `SUM(capacity × price_in_new_syp)` over active courses —
what the institute would take at full occupancy, which is what "expected" means against a
capacity figure.

### 2.3 The audit log is written, not just read

`GET /system/audit-logs` is worthless over an empty table, and the contract's own example
is a `reverse_transaction` on `TreasuryTransactions` — an operation this API already
performs. Seeding it would be worse than useless: it would make a broken writer look fine.

**Decision:** a small `AuditLogger` (undecorated, like `FileStorageService` and
`InventoryMovementService`) with one method, called explicitly from the sensitive operations
this codebase owns. Explicitly, not by model observer: the contract's `action` values are
*intents* (`reverse_transaction`), and an observer sees only that a row appeared.

The covered set, fixed and testable:

| action | written by |
|---|---|
| `record_transaction`, `reverse_transaction`, `adjust_transaction`, `close_treasury` | `TreasuryService` |
| `record_payment`, `adjust_student`, `withdraw_student` | `StudentFinanceService` |
| `payout_instructor`, `action_advance`, `submit_payroll` | `AccountantPayrollService` |
| `adjust_inventory`, `apply_reconciliation`, `claim_deliverable` | `InventoryService` |
| `update_shipment_status` | `ShipmentService` |
| `create_user` | `UserService` |
| `create_batch` | `CourseBatchService` |
| `create_backup` | `SystemBackupService` |

A test asserts this list against the code, so an operation added later without an audit call
is caught.

`ip_address` comes from `request()->ip()`. Under Octane that is per-request state and must be
read at call time, never cached on the service — see the project's Octane note.

**The audit log is append-only.** No update path, no delete path, no `deleted_at`. Same
treatment as `inventory_adjustments`, and for the same reason: guarded by convention and a
test rather than a second driver-guarded MySQL trigger.

### 2.4 Staff notifications are generated by the events they describe

The contract shows two types: `low_stock` and `unpaid_student`. Both are conditions this API
already detects and currently discards.

**Decision:** `staff_notifications`, branch-scoped, written at the two points where the
condition becomes true:

- **`low_stock`** — when a movement leaves `quantity <= min_quantity` **and the previous
  quantity was above it**. The edge, not the state: re-notifying on every subsequent
  movement while a shelf sits low would bury the feed.
- **`unpaid_student`** — when the arrears gate refuses a deliverable claim.

Written after the transaction that caused them, so a rolled-back movement leaves no
notification about a shelf that never moved.

This is deliberately *not* the student-facing `student_alerts` table, which is a different
audience with a different lifecycle.

### 2.5 Tasks arrive from another role

`GET /tasks` and `PUT /tasks/{id}/status` exist; **there is no `POST /tasks` in the
contract**, and `senderRole` in the example is `teacher`. Tasks are assigned *to* the
accountant by someone else, so within this API they are read-plus-acknowledge.

**Decision:** build exactly the two endpoints. `staff_tasks` is seeded so the read is
exercisable, and the absence of a create route is recorded as intended, not as an omission.
This is the one place a seeder backs a workflow table, and it is because no endpoint in
scope can write one.

### 2.6 Backups are a pure-PHP data dump

**Correction to an earlier draft of this section.** It claimed `mysqldump` and `sqlite3`
were both absent from the container and made that the reason. They are not absent —
`/usr/bin/mysqldump` and `/usr/bin/sqlite3` are both there. The original check piped `which`
through `head -4`, and four docker-compose warning lines consumed the output, so empty output
was read as absence. Task 6 caught it.

The decision stands, for the reason that actually holds: **one technique has to cover both
engines.** CI runs SQLite and production runs MySQL, so shelling out means two code paths,
two escaping regimes and two sets of failure modes — and the SQLite path would be the one
every test exercises while the MySQL path shipped unverified. A pure-PHP dump is a single
path both drivers execute identically, which is the only arrangement in which the tests are
evidence about production.

Shelling out would also put database credentials on a command line and make the feature
depend on a binary in the image, which is a deployment property rather than an application
one.

**Decision:** `SystemBackupService` writes a **logical, data-only** dump in pure PHP —
every table enumerated from the schema, rows read in chunks, emitted as `INSERT` statements
to the `local` disk. It runs identically on MySQL and SQLite.

The file header states, in the file itself, what it is:

> data only — no schema, no triggers, no views. Restore over a freshly migrated database:
> `php artisan migrate:fresh` then import this file.

That is honest and it is a working strategy for this app, because migrations are the schema
source of truth. It matters that it is written down: `main_treasury_logs` carries the
`prevent_treasury_logs_deletion` trigger, which a data-only dump does **not** contain, and
restoring without re-running migrations would silently drop that protection.

`database_backups` records every attempt including failures — a backup system that only
records successes cannot tell you it stopped working.

Two consequences recorded rather than discovered later:

- **`migrations` is excluded from the dump.** The documented restore runs `migrate:fresh`
  first, which writes that table itself; a second copy of those rows breaks the next
  `migrate` and every rollback.
- **The dump runs synchronously inside the request.** Fine at this data volume, but on a
  large institute it will eventually outlive the RoadRunner request timeout, and the evidence
  of that is a row stuck at `pending`. Queueing it is the fix — the same later decision
  `created_by`'s nullability already anticipates.

**Not stubbed.** The standing instruction is to stub only what has no table. This has a table
and a workable implementation.

### 2.7 The contract PDF stays stubbed, and says so

`GET /courses/{id}/contract-pdf` returns `downloadUrl` + `expiresAt`, exactly as
`POST /reports/export` already does, carrying the same `TO-DO` comment. `barryvdh/laravel-dompdf`
is still not in `composer.json`; Phase 1 recorded that, and installing it is out of scope
here. `courses.contract` holds the text that will be rendered.

### 2.8 The WebSocket is documented, not built

`WS /ws/notifications` is not an HTTP endpoint and the contract marks it *"Visual only"*.
No broadcaster is configured in this app. `GET /notifications` is the polling equivalent and
returns the same payload shape. Recorded in the open-items file rather than faked with a
route that cannot upgrade a connection.

---

## 3. Schema

### 3.1 Modified

| Table | Change | Why |
|---|---|---|
| `courses` | `+ capacity` unsigned int, nullable | §2.2 |

### 3.2 New — `course_batches`

```
id
code                string unique            -- 'BATCH-2026-09'
course_id           FK courses restrictOnDelete
branch_id           FK branches restrictOnDelete
teacher_id          FK teachers restrictOnDelete
instructor_name     string                   -- frozen copy of what was typed
start_date          date
schedule_days       json                     -- ['SUN','TUE','THU']
total_sessions      unsignedSmallInteger
max_capacity        unsignedSmallInteger
status              string default 'active'  -- active|completed|cancelled
created_by          FK employees restrictOnDelete
timestamps, softDeletes
index(course_id, status), index(branch_id)
```

`schedule_days` is JSON rather than a pivot: it is a fixed 7-value set read only as a whole,
and Laravel casts it natively on both drivers.

### 3.3 New — `course_batch_sessions`

```
id
course_batch_id  FK cascadeOnDelete
lesson_plan_id   FK lesson_plans nullable nullOnDelete   -- §2.1
sequence         unsignedSmallInteger    -- 1..total_sessions
session_date     date
timestamps
unique(course_batch_id, sequence)
index(session_date)
```

### 3.4 New — `audit_logs` (append-only)

```
id
user_id       FK users nullable nullOnDelete   -- null once the actor is deleted
employee_id   FK employees nullable nullOnDelete
branch_id     FK branches nullable nullOnDelete
action        string      -- 'reverse_transaction'
entity_name   string      -- 'TreasuryTransactions'
entity_id     string nullable
ip_address    string(45) nullable   -- 45 = an IPv6 literal with an embedded IPv4 tail
metadata      json nullable
created_at    timestamp   -- created_at only; a log line is never updated
index(user_id), index(action), index(created_at), index(branch_id)
```

Nullable actor FKs on purpose: `users` soft-deletes, but an audit row must survive a hard
delete of the person it describes. A log that vanishes with its subject is not an audit log.

### 3.5 New — `staff_notifications`

```
id
branch_id    FK branches cascadeOnDelete
type         string     -- low_stock|unpaid_student
title        string
message      text
entity_name  string nullable
entity_id    string nullable
read_at      timestamp nullable    -- null = unread, and records WHEN, per student_alerts
timestamps
index(branch_id, read_at), index(type)
```

### 3.6 New — `staff_tasks`

```
id
branch_id            FK branches cascadeOnDelete
title                string
description          text nullable
sender_employee_id   FK employees restrictOnDelete
assignee_employee_id FK employees nullable nullOnDelete   -- null = the whole branch
due_date             date nullable
priority             string default 'medium'   -- low|medium|high
status               string default 'pending'  -- pending|in_progress|completed
completed_at         timestamp nullable
timestamps, softDeletes
index(branch_id, status)
```

### 3.7 New — `database_backups`

```
id
code             string unique          -- 'BK-20260815-001'
file_name        string
file_path        string nullable        -- null when the attempt failed
disk             string default 'local'
file_size_bytes  unsignedBigInteger default 0
status           string default 'pending'  -- pending|completed|failed
error            text nullable
table_count      unsignedSmallInteger default 0
row_count        unsignedBigInteger default 0
created_by       FK employees nullable nullOnDelete   -- null = the scheduler
timestamps
index(status), index(created_at)
```

---

## 4. Endpoints

All under the existing `accountant` prefix inside the `auth:sanctum` group, in Phase 1's
`{ status, message, data }` envelope with `pagination` a root-level sibling.

| # | Method | Path | Service |
|---|---|---|---|
| 1 | GET | `/accountant/courses` | `CourseBatchService::courses()` |
| 2 | POST | `/accountant/courses/batches` | `CourseBatchService::createBatch()` |
| 3 | GET | `/accountant/courses/{id}/contract-pdf` | `CourseBatchService::contractPdf()` |
| 4 | GET | `/accountant/system/audit-logs` | `SystemService::auditLogs()` |
| 5 | GET | `/accountant/notifications` | `StaffFeedService::notifications()` |
| 6 | GET | `/accountant/tasks` | `StaffFeedService::tasks()` |
| 7 | PUT | `/accountant/tasks/{id}/status` | `StaffFeedService::updateTaskStatus()` |
| 8 | POST | `/accountant/system/backups` | `SystemBackupService::create()` |
| 9 | GET | `/accountant/system/backups` | `SystemBackupService::index()` |

Three services — `CourseBatchService`, `StaffFeedService`, `SystemService` — plus the
undecorated `AuditLogger` and `SystemBackupService`. Grouping notifications with tasks keeps
"the accountant's inbox" in one place; audit logs and backups are both system-administration
reads.

### 4.1 Branch rules

Phase 2's §2.2 pattern continues: written into the services by hand, no new middleware.

| Operation | Rule |
|---|---|
| `GET /courses` | caller's branch (`courses` has `branch_id`) |
| `POST /courses/batches` | `branchId` must equal the caller's branch — 403 |
| `GET /notifications`, `GET /tasks` | caller's branch only; this is *their* inbox |
| `PUT /tasks/{id}/status` | task must be in the caller's branch — 403, nothing written |
| `GET /system/audit-logs` | caller's branch, unless the row has no branch |
| backups | institute-wide; a database dump is not per-branch |

### 4.2 Batch creation, in one transaction

1. resolve the course (id or code) and the instructor (`instructorId` **or**
   `instructorName`, matched against `teachers`, 422 if neither resolves — Phase 2's
   `InventoryItem::resolve()` precedent)
2. reject a `scheduleDays` value outside the seven, and an empty array — an empty schedule
   generates nothing and would report success
3. insert the batch, stamp `code = 'BATCH-'.id`
4. generate `total_sessions` dated sessions, skipping holidays, each with its `lesson_plans`
   row
5. write the audit entry

A batch whose schedule cannot be generated must not exist, which is why 3–5 share a
transaction.

---

## 5. Cache

Following Phase 2 §5.1 exactly: TTL 3600, flat string keys, no tags, `Cache::add` before
`Cache::increment` inside `DB::afterCommit()`, page from `request()->integer('page', 1)`,
**every key carries its branch**.

```
courses_v{n}_{branchId}
staff_feed_v{n}_{branchId}_notifications_page_{p}_{perPage}
staff_feed_v{n}_{branchId}_tasks_{status}_page_{p}_{perPage}
audit_logs_v{n}_{branchId}_{userId}_{action}_page_{p}_{perPage}
```

Counters: `courses_version`, `staff_feed_version`, `audit_version`.

Three counters rather than Phase 2's one because these three domains genuinely do not move
together — a batch creation has nothing to do with a task being ticked off. Backups are not
cached: the list is short, and a stale backup list is a safety problem, not a performance one.

**`audit_version` and `staff_feed_version` are bumped by their writers**, not by a Cached
decorator. `AuditLogger` and `StaffNotifier` are both undecorated, and — more to the point —
both are called from services that are *not* on the pipeline whose cache they invalidate: a
notification is written from `InventoryMovementService` and `InventoryService`, neither of
which is a `StaffFeedService`. No decorator is on the call path, so the bump lives in the
writer.

(An earlier draft of this paragraph called `audit_version` "the one place" this phase breaks
the writes-bump-in-the-decorator shape. There are two, for the same reason.)

---

## 6. Testing

```
tests/Unit/Services/Accountant/CourseBatchServiceTest.php
tests/Unit/Services/Accountant/BatchScheduleGenerationTest.php
tests/Unit/Services/Accountant/AuditLoggerTest.php
tests/Unit/Services/Accountant/SystemBackupServiceTest.php
tests/Feature/Accountant/CourseEndpointsTest.php
tests/Feature/Accountant/StaffFeedEndpointsTest.php
tests/Feature/Accountant/SystemEndpointsTest.php
```

Cases that are not optional, each one a bug class this project has already shipped:

1. **No MySQL-only SQL** — verified on both drivers, every time.
2. **Schedule generation lands exactly `total_sessions` sessions**, on the right weekdays,
   with no holiday among them, and `sequence` contiguous from 1.
3. **A batch that fails mid-generation leaves nothing** — no batch, no sessions, no lesson
   plans.
4. **Occupancy excludes uncapacitated courses** rather than dividing by zero.
5. **The audit action list matches the code** — an operation added without an audit call
   fails the test.
6. **`low_stock` fires on the crossing, not on the state** — a second movement while
   already low writes no second notification.
7. **A rolled-back movement writes no notification.**
8. **Foreign-branch task status change → 403, nothing written.**
9. **A failed backup is still recorded**, with its error.
10. **Cross-branch cache isolation** on all three keyed reads.

---

## 7. Out of scope

- **The WebSocket** (§2.8) — documented; no broadcaster is configured.
- **`POST /tasks`** (§2.5) — not in the contract; tasks originate in another role's API.
- **PDF and Excel rendering** — `barryvdh/laravel-dompdf` still absent; the contract-PDF and
  report-export endpoints return their URL contract and generate nothing.
- **Schema in the backup** (§2.6) — data only, by necessity, stated in the file header.
- **Scheduled/automatic backups.** `database_backups.created_by` is nullable for a scheduler
  that does not exist yet; wiring one to the Laravel scheduler is a later decision.
- **Authorization beyond `auth:sanctum`** — unchanged across all three phases.

---

## 8. ERD

6 new tables plus `courses.capacity`, drawn as a third band clear of the Phase 2 band
(which sits at y −1500..−930), same style as the Phase 1 and Phase 2 clusters.

Target: **70 → 76 table shapes.** As before, FK columns carry their markers and relationship
**edges are not drawn**.

Note for whoever reads the earlier specs: the "257 → 265" figures quoted in Phase 1 and
Phase 2 were produced by a grep that also matched `tableRow` child cells. The real counts are
62 → 70 → 76.
