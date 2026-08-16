# Accountant Role API — Phase 4 Design: the v4 Gap-Analysis Contracts

**Date:** 2026-08-16
**Source contract:** Postman collection *"Academy & Finance Management System API - v4 (APIs الناقصة - Gap Analysis)"* — 27 requests across 5 folders, derived by the frontend team from an actual diff between their Container components and v3.
**Predecessors:** [Phase 1](2026-08-13-accountant-role-api-phase1-design.md) · [Phase 2](2026-08-15-accountant-api-phase2-inventory-shipping-design.md) · [Phase 3](2026-08-15-accountant-api-phase3-courses-system-design.md)
**Status:** approved design, pending implementation plan

**54 → 80 routes.** Every endpoint is Accountant-role and follows the established folder,
decorator and branch-scoping conventions.

**27 endpoints but 26 routes**, corrected during Task 5: endpoint 22
(`GET /tasks?direction=sent`) is a *query parameter* on the `GET /tasks` route Phase 3
already shipped, not a new route. An earlier draft of this line said 81 and made every
downstream target one too high. The ERD's 81 is a count of *tables* and is unaffected.

> **Testing scope, by owner instruction:** dedicated **unit tests are skipped** this phase.
> Route-coverage and schema assertions are still written, and the full suite still runs on
> both drivers after every task — those are what catch regressions in the 670 tests already
> passing. §8 records what this leaves uncovered.

---

## 1. What already exists

The frontend's gap analysis is against v3, not against this codebase, so a third of it is
already backed. Sorted by what it costs us:

| Cost | Count | Endpoints |
|---|---|---|
| **Reuses existing tables** | 15 | fines list/pay, student summary, closure verify, notification read/send, task send/sent-list, revenue sources, monthly breakdown, dashboard activities/dismiss, payroll record edit/pay, inventory item creation ×2 |
| **New table** | 12 | dispense + operations log, registration receipts, the payroll approval state machine, shipment receipt confirmation, dashboard overview |

**5 new tables, 4 new columns.** No existing table is restructured.

---

## 2. Cross-cutting decisions

### 2.1 Two Phase 3 open items close here

- **Open item 12** said there is no `POST /tasks` because tasks originate in another role's
  API. v4 supplies it (`TasksContainer.jsx -> handleSendTask`), so the accountant *is* a
  sender. `staff_tasks.sender_employee_id` already exists and needs no change;
  `GET /tasks?direction=sent` is the same table filtered by sender rather than branch.
- **Notifications had no read path.** `staff_notifications.read_at` was built in Phase 3 and
  nothing could set it. `PUT /notifications/:id/read` does.

### 2.2 SYP-old stays dropped

Several v4 bodies carry `sypOld` / `sypOldAmount` legs. Phase 1 §2.1 dropped that currency
entirely — it was cancelled by the government — and three phases of schema assume two legs.

**Decision unchanged: `sypOld` fields are accepted and ignored**, never persisted. Sending a
non-zero `sypOld` is a **422**, not a silent discard: silently dropping money a cashier says
they took is the worst possible failure on this surface.

### 2.3 Every money movement still goes through `TreasuryService::record()`

Four v4 endpoints move cash — dispense-with-payment, fine payment, receipt collection, and
individual salary payment. Each returns a `treasuryTransactionId`, and the contract
descriptions say so explicitly ("ترحيلها تلقائياً كسند قبض بالخزينة").

**None of them may write `main_treasury_logs` directly.** They call `TreasuryService::record()`,
which holds the exchange-rate guard, the negative-amount guard, the drawer lock and the
audit line. Bypassing it re-opens every bug Phase 1 closed.

USD banknote serials reuse `usd_banknote_serials` and the existing
`branches.require_100_dollar_serial` rule.

### 2.4 A dispense is not a deliverable

`POST /inventory/branch/:branchId/dispense` looks like Phase 2's
`POST /students/:id/deliverables/claim`, and is deliberately **not** merged with it:

| | claim | dispense |
|---|---|---|
| recipient | a `students` row | student **or teacher or admin**, by free-text name |
| money | none | optional payment, posted to the treasury |
| arrears gate | blocks on debt | none — it is a sale, payment is taken now |

`student_deliverables.student_id` is a real FK, so it cannot hold a teacher or an
administrator. Forcing it would mean a nullable FK plus a free-text name plus a category
discriminator — i.e. a different table wearing the first one's name.

**Decision: `inventory_operations`**, which is also what `GET .../operations` reads. One
table, two endpoints, and the operations log is a real record rather than the frontend's
current `useState`.

Stock still moves only through `InventoryMovementService` (Phase 2 §2.3), so a dispense
writes an `inventory_adjustments` row like everything else.

### 2.5 Registration receipts are a collection queue, not a second enrolment

`registration_receipts` overlaps `student_course` (`total_price`, `paid`, `due_date`) and the
temptation is to reuse it. The contract's semantics are different enough to justify a table:

- a receipt has a **`requiredNowUSD`** — the instalment due *at this moment*, which the
  enrolment has no concept of
- collection is **strict-match**: paying anything other than `requiredNow` exactly is a
  **400** (`handleConfirmCollection` enforces it in the frontend today)
- a receipt has its own lifecycle (`pending → collected`) independent of the enrolment's

**Decision:** `registration_receipts` links to `student_course` and is the *queue*; collecting
one still writes the payment through `StudentFinanceService`, so `student_course.paid` and the
treasury stay the single source of truth for what was actually received. The receipt records
what was *asked for*.

### 2.6 The payroll approval workflow needs a per-period row

v4 adds a seven-state machine that the schema cannot express:

```
draft → pending_approval → payroll_approved → funds_requested
      → funds_sent_notification → funds_received → paid
                    ↘ rejected (with reason)
```

`teacher_payrolls.status` / `employee_payrolls.status` are **per-person** strings
(`draft|pending_approval|approved`). The v4 states are **per-period** facts — "the manager
approved August", "the money arrived" — and duplicating them across every row would let two
people's rows disagree about whether August was approved.

**Decision: `payroll_periods`**, one row per `(branch_id, month, year)`, holding the approval
state, the rejection reason, the requested and transferred amounts, and who did what when.
The per-person `status` columns keep their existing meaning and are untouched.

**`POST /payroll/records/:id/pay` refuses with 409 unless the period is `funds_received`** —
the contract pins that error, and it is the rule the whole state machine exists to enforce.

### 2.7 `payroll/records/:id` spans two tables

There is no single `payroll_records` table: teachers and employees are paid from
`teacher_payrolls` and `employee_payrolls`. The contract's example id is `STF-101`.

**Decision: a prefixed composite id** — `EMP-{id}` for `employee_payrolls`, `TCH-{id}` for
`teacher_payrolls`, resolved by one helper, 422 on an unrecognised prefix. Bare integers are
rejected rather than guessed: guessing picks the wrong person's salary half the time.

### 2.8 Dashboard activities are the audit log

`GET /dashboard/activities` wants "recent financial operations, by user, with a relative
time". That is exactly `audit_logs`, built in Phase 3 and already written by sixteen call
sites. Nothing new is recorded.

`DELETE /dashboard/activities/:id` cannot delete an audit line — the log is append-only by
design (Phase 3 §2.3), and letting the dashboard erase the audit trail would be the single
worst change in this project.

**Decision: `dashboard_activity_dismissals`**, one row per `(employee_id, audit_log_id)`.
Dismissal is **per-user and non-destructive** — it hides the line from that accountant's
dashboard and changes nothing about the record. The contract's `DELETE` verb is honoured at
the URL; what it deletes is the dismissal-worthiness, not the fact.

### 2.9 The two dashboard endpoints are flagged in the contract itself

The v4 descriptions for `/dashboard/overview` and `/dashboard/activities` carry a **⚠️**
saying `AccDashboardContainer.jsx` was never supplied and the shapes were *inferred from
View props*. Built to the contract as given, and recorded in the open-items file as the
endpoints most likely to need reshaping when the real container lands.

`stats.monthlyRevenue.total` is a **pre-formatted string** (`"$128,500"`) in the mock and
`growth` a string (`"+12.4%"`). Reproduced exactly, per the project's standing rule that the
Postman example is authoritative — with the numeric values alongside under
`*_syp_new` keys, so the frontend can stop parsing strings when it wants to.

### 2.10 Shipment receipt confirmation is not a status update

`POST /shipments/receipts/confirm` takes a **tracking number**, not a shipment id, and is
raised by the *receiving* branch. Phase 2's `PUT /shipments/{id}/status` is the sender's
action and is branch-guarded to the source.

**Decision:** a separate `shipment_receipt_confirmations` row keyed on `tracking_no`, which
records the receiving branch's assertion. It resolves the shipment when the tracking number
matches one and stores the free text when it does not — the frontend's flow is a clerk
typing a number off a paper waybill, which may arrive before the shipment row exists.

It does **not** silently flip the shipment to `delivered`; that stays the explicit ladder
transition, so the two records can be reconciled rather than one overwriting the other.

---

## 3. Schema

### 3.1 Modified

| Table | Change | Why |
|---|---|---|
| `staff_notifications` | `+ target_role` string nullable | `POST /notifications` targets a role |
| `staff_tasks` | `+ recipient_name` string nullable, `+ recipient_role` string nullable | the contract sends free text; the named person may have no `employees` row |
| `student_fines` | `+ paid_at` timestamp nullable | `GET /financials/fines` reports `status` and a payment date |

### 3.2 New — `inventory_operations` (§2.4)

```
id
code                    string unique          -- 'OP-1002'
branch_id               FK branches restrictOnDelete
inventory_item_id       FK restrictOnDelete
inventory_adjustment_id FK nullable nullOnDelete   -- the stock movement it caused
treasury_log_id         FK main_treasury_logs nullable nullOnDelete   -- §2.3
quantity                unsignedInteger
tx_type                 string                 -- sale|issue|return
recipient_category      string                 -- student|teacher|admin
recipient_name          string
academic_id             string nullable        -- 'STU-2026-101' when a student
student_id              FK students nullable nullOnDelete  -- resolved when academic_id matches
amount_usd              decimal(15,2) default 0
amount_syp_new          decimal(15,2) default 0
performed_by            FK employees restrictOnDelete
timestamps
index(branch_id, created_at), index(tx_type)
```

### 3.3 New — `registration_receipts` (§2.5)

```
id
code                string unique            -- 'REC-2026-101'
branch_id           FK branches restrictOnDelete
student_course_id   FK student_course cascadeOnDelete
total_amount_usd    decimal(15,2)
required_now_usd    decimal(15,2)            -- the instalment due now; §2.5
paid_amount_usd     decimal(15,2) default 0
next_due_date       date nullable
status              string default 'pending' -- pending|collected|cancelled
notes               text nullable
treasury_log_id     FK nullable nullOnDelete
collected_by        FK employees nullable nullOnDelete
collected_at        timestamp nullable
timestamps, softDeletes
index(branch_id, status)
```

`remainingUSD` is **computed** (`total - paid`), never stored — the third-number rule that
Phase 2 §3.5 applied to shipment totals.

### 3.4 New — `payroll_periods` (§2.6)

```
id
branch_id                 FK branches restrictOnDelete
month                     unsignedTinyInteger      -- 1..12
year                      unsignedSmallInteger
approval_status           string default 'draft'
rejection_reason          text nullable
requested_amount_syp_new  decimal(15,2) default 0
transferred_amount_syp_new decimal(15,2) default 0
submitted_by / approved_by / funds_confirmed_by   FK employees nullable nullOnDelete
submitted_at / approved_at / funds_requested_at / funds_sent_at / funds_received_at  timestamp nullable
timestamps
unique(branch_id, month, year)
```

The unique key is the point: one row per branch-month, so "was August approved?" has exactly
one answer.

### 3.5 New — `dashboard_activity_dismissals` (§2.8)

```
id
employee_id    FK employees cascadeOnDelete
audit_log_id   FK audit_logs cascadeOnDelete
created_at     timestamp useCurrent
unique(employee_id, audit_log_id)
```

### 3.6 New — `shipment_receipt_confirmations` (§2.10)

```
id
code                 string unique       -- 'SHPCNF-91'
tracking_no          string
shipment_id          FK shipments nullable nullOnDelete   -- resolved when it matches
branch_id            FK branches restrictOnDelete         -- the confirming branch
destination_branch   string nullable                      -- as typed
carrier              string nullable
notes                text nullable
confirmed_by         FK employees restrictOnDelete
timestamps
index(tracking_no)
```

---

## 4. Endpoints

All under `accountant`, inside `auth:sanctum`, in the `{status, message, data}` envelope with
`pagination` a root-level sibling.

| # | Method | Path | Service |
|---|---|---|---|
| 1 | POST | `/inventory/branch/{branchId}/items` | `InventoryService::addStockItem()` |
| 2 | POST | `/inventory/main/items` | `InventoryService::addStockItem()` (main resolved) |
| 3 | POST | `/inventory/branch/{branchId}/dispense` | `InventoryService::dispense()` |
| 4 | GET | `/inventory/branch/{branchId}/operations` | `InventoryService::operations()` |
| 5 | PUT | `/notifications/{id}/read` | `StaffFeedService::markNotificationRead()` |
| 6 | GET | `/financials/students/summary` | `StudentFinanceService::summary()` |
| 7 | GET | `/financials/fines` | `StudentFinanceService::fines()` |
| 8 | POST | `/financials/fines/{id}/pay` | `StudentFinanceService::payFine()` |
| 9 | GET | `/registration/receipts` | `RegistrationReceiptService::index()` |
| 10 | POST | `/registration/receipts/{id}/collect` | `RegistrationReceiptService::collect()` |
| 11 | POST | `/treasury/closures/verify` | `TreasuryService::verifyClosure()` |
| 12 | PUT | `/payroll/consolidated/{period}/approve` | `AccountantPayrollService::approvePeriod()` |
| 13 | PUT | `/payroll/consolidated/{period}/reject` | `…::rejectPeriod()` |
| 14 | POST | `/payroll/consolidated/{period}/request-funds` | `…::requestFunds()` |
| 15 | POST | `/payroll/consolidated/{period}/funds-transfer` | `…::recordFundsTransfer()` |
| 16 | PUT | `/payroll/consolidated/{period}/funds-transfer/confirm` | `…::confirmFunds()` |
| 17 | PUT | `/payroll/records/{id}` | `…::updateRecord()` |
| 18 | POST | `/payroll/records/{id}/pay` | `…::payRecord()` |
| 19 | GET | `/reports/financial/revenue-sources` | `FinancialReportService::revenueSources()` |
| 20 | GET | `/reports/financial/monthly-breakdown` | `…::monthlyBreakdown()` |
| 21 | POST | `/tasks` | `StaffFeedService::createTask()` |
| 22 | GET | `/tasks?direction=sent` | `StaffFeedService::tasks()` (extended) |
| 23 | POST | `/notifications` | `StaffFeedService::createNotification()` |
| 24 | POST | `/shipments/receipts/confirm` | `ShipmentService::confirmReceipt()` |
| 25 | GET | `/dashboard/overview` | `DashboardService::overview()` |
| 26 | GET | `/dashboard/activities` | `DashboardService::activities()` |
| 27 | DELETE | `/dashboard/activities/{id}` | `DashboardService::dismissActivity()` |

`{period}` is the project's existing `M-Y` format (`Aug-2026`), parsed with
`Carbon::createFromFormat` as everywhere else in the payroll code.

### 4.1 Branch rules

Unchanged from Phase 2 §2.2 — written into the services by hand, no middleware.
Writes are the caller's own branch; `/inventory/branch/{branchId}/*` mutations **403** for a
foreign branch with nothing written. Dashboard and reports are the caller's branch.

### 4.2 One new service, six extended

New: **`RegistrationReceiptService`**, **`DashboardService`** — both `Logged(Cached(Base))`,
both registered in `AppServiceProvider`.

Extended: `InventoryService`, `StaffFeedService`, `StudentFinanceService`, `TreasuryService`,
`AccountantPayrollService`, `FinancialReportService`, `ShipmentService`. Their interfaces gain
methods, so **both decorators of each must gain them too** — an interface method with no
decorator implementation is a fatal error at resolve time, and
`AccountantRouteCoverageTest` will catch it.

### 4.3 Audit

`AuditAction` gains: `dispense_inventory`, `pay_fine`, `collect_receipt`, `approve_payroll`,
`reject_payroll`, `pay_payroll_record`, `create_task`, `send_notification`, `confirm_shipment_receipt`.

Phase 3's coverage test asserts every enum case is emitted by its owning file, so each of
these is enforced the moment it is declared.

---

## 5. Cache

Per Phase 2 §5.1: TTL 3600, flat keys, `Cache::add` before `Cache::increment` inside
`DB::afterCommit()`, **every key carries its branch**, page from `request()->integer('page', 1)`.

New counters: `registration_version`, `dashboard_version`, `payroll_period_version`.
Existing counters (`inventory_version`, `staff_feed_version`, `student_finance_version`,
`treasury_version`, `audit_version`) are bumped by the endpoints that touch their data.

**Cross-counter bumps this phase needs**, because these endpoints write across domains:

| Endpoint | Bumps |
|---|---|
| dispense | `inventory_version` **+** `treasury_version` |
| fine payment | `student_finance_version` **+** `treasury_version` |
| receipt collection | `registration_version` **+** `student_finance_version` **+** `treasury_version` |
| salary payment | `payroll_period_version` **+** `treasury_version` |

Phase 1 shipped a cross-service staleness bug by missing exactly this.

---

## 6. Out of scope

- **SYP-old** (§2.2) — dropped since Phase 1; non-zero values are refused, not stored.
- **Role-based authorization.** Still `auth:sanctum` only — Phase 3 open item 16. v4 adds
  endpoints whose contract descriptions say "من المدير" (manager-only): payroll approval,
  rejection, and the funds transfer. **They are not gated**, and that is now materially worse
  than before, because the contract explicitly names a different actor. Recorded as the
  headline open item.
- **PDF/Excel** — `barryvdh/laravel-dompdf` still absent.
- **The WebSocket** — unchanged from Phase 3.
- **Unit tests** — skipped by owner instruction; see §8.

---

## 7. ERD

5 new tables, 4 new columns, drawn as a fourth band clear of the Phase 3 band
(y −2200..−1750), same purple `#e1d5e7`/`#9673a6` as every previous band. FK columns carry
their markers; **edges are not drawn**.

Target: **76 → 81 table shapes.**

---

## 8. What skipping unit tests leaves uncovered

Recorded plainly so it is a known debt rather than a surprise:

- the strict-match rule on receipt collection (§2.5) has no test proving a wrong amount is
  refused
- the payroll state machine (§2.6) has no test proving `pay` is refused before
  `funds_received`
- the `sypOld` refusal (§2.2) is unproven
- cross-counter cache bumps (§5) are unproven, and a missed bump is silent
- dispense's stock-and-treasury atomicity is unproven

Route coverage, schema assertions and the full 670-test suite still run every task, so
*regressions* are caught. What is not caught is a **new** endpoint being wrong in a way that
touches nothing old. These five are the first tests to write when the owner wants them.
