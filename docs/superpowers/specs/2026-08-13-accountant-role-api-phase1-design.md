# Accountant Role API — Phase 1 Design

**Date:** 2026-08-13
**Source contract:** Postman collection *"Academy & Finance Management System API - v3 (With Mock Examples)"*
**Status:** approved design, pending implementation plan

---

## 1. Why this is phased

The collection carries **56 requests across 7 folders**. Mapped against the schema:

- ~17 are backed by real tables
- ~10 are partially backed
- ~27 have **no table at all**

Folder 2 (inventory & shipping, 13 requests) is 0% backed — there is no physical-stock
table anywhere. `library_files` is the *digital* library (`path`, `size_bytes`, `file_type`).

Building all 56 at once would mean shaping an entire inventory subsystem before its ERD
exists. So the work splits:

| Phase | Content | Count |
|---|---|---|
| **1 (this spec)** | Bootstrap + exchange rates, student financials, treasury, payroll, reports + users | **32** |
| 2 | Inventory & shipping | 13 |
| 3 | Courses/batches, audit logs, staff tasks, backups, notifications | 10 |

`POST /auth/login` is excluded — it already exists as `POST /api/login`.
The WebSocket entry is not an HTTP endpoint and is documented, not built.

---

## 2. Cross-cutting decisions

### 2.1 Currency

The contract is tri-currency (USD / SYP-new / SYP-old) against a live rate. The schema
stores bare `decimal(15,2)` with no currency marker.

**Decision: SYP-old is dropped entirely** — the currency was cancelled by the government.
Every `sypOldRate`, `sypOldAmount`, `actualSYPOld` and the `sypOld` leg of
`paymentsBreakdown` is removed from the response contract.

Remaining model:

- `exchange_rates` is a real table. Its rows *are* the history — no separate history table.
- Existing bare decimals keep their meaning as **SYP-new**.
- A single payment may be part USD and part SYP-new, which one `amount` column cannot
  represent. Treasury logs therefore gain `paid_usd`, `paid_syp_new` and `rate_used`.
- `rate_used` is stamped **at write time**. A receipt reprinted a year later must show the
  rate that was actually applied, not today's.

### 2.2 A student payment IS a treasury log

`main_treasury_logs` already has `source_type` + `source_id` — a polymorphic pointer.
A student payment is one row: `transaction_type = income`, `source_type = 'student_course'`,
`source_id = <student_course.id>`.

- **Statement** = logs filtered by that source.
- **Receipt id** = the treasury log id.
- `student_course.paid` / `total_price` remain the running totals, updated in the **same**
  `DB::transaction` as the log insert.

The cash drawer and the student ledger cannot disagree, because they are one write.

### 2.3 Branch scoping

All money models (`MainTreasury`, `MainTreasuryLog`, `StudentCourse`, `EmployeePayroll`,
`TeacherPayroll`, `ReservationFine`, `StudentCertificateRequest`) use `BelongsToBranch`,
so scoping is automatic from `auth()->user()->employee->branch_id`.

Three deliberate exceptions:

- `Teacher` and `Student` have **no** `branch_id` column and no trait. Scope them through
  `teacher_courses.branch_id` / `student_course.branch_id`.
- `EmployeeLedger` has neither — the deductions log must join through `employees`.
- `GET /reports/branches/comparison` is cross-branch by definition and must call
  `withoutGlobalScope('branch')` — never `withoutGlobalScopes()`, which would also strip
  `SoftDeletes` and leak deleted rows.

---

## 3. Schema changes

### 3.1 New tables

```
exchange_rates
  id, syp_new_rate decimal(12,2), notes text?, updated_by → employees?, timestamps

usd_banknote_serials
  id, treasury_log_id → main_treasury_logs cascade, serial_number, denomination decimal(8,2),
  student_id → students?, timestamps, index(serial_number)

treasury_closures
  id, branch_id, treasury_id → main_treasuries, employee_id, closure_date date,
  expected_syp_new, actual_syp_new, discrepancy, notes text?, is_locked bool,
  timestamps, unique(treasury_id, closure_date)

payroll_advances
  id, branch_id, employee_id?, teacher_id?, amount decimal(12,2), reason text,
  status enum(PayrollAdvanceStatus), requested_by → employees,
  actioned_by → employees?, actioned_at?, timestamps
```

### 3.2 Modified tables

Original migration files are edited in place (per the standing instruction that migrations
are the source of truth and should be edited rather than patched). This requires
`migrate:fresh --seed`.

- **`main_treasury_logs`** — add `paid_usd`, `paid_syp_new`, `rate_used`, `category`,
  `title`, `reversal_of_id` (self-FK, nullable, unique). The unique constraint is what makes
  double-reversal impossible at the database level rather than in service code.
- **`student_course`** — add `due_date` date?, `withdrawn_at` timestamp?,
  `withdrawal_reason` text?
- **`branches`** — add `require_100_dollar_serial` bool default true (the contract's
  `branchSettings`)

### 3.3 Enums

New: `App\Enums\PayrollAdvanceStatus` — `PENDING`, `APPROVED`, `REJECTED`.
Reused as-is: `TreasuryLogType` (`income` / `expense`).

Enum values are referenced from the migration via `PayrollAdvanceStatus::values()`, never
hardcoded, matching the 12 existing enum columns.

### 3.4 Known issue, deliberately untouched

`create_main_treasury_logs_table.php` contains a MySQL-only `SIGNAL SQLSTATE '45000'`
trigger that fails on SQLite and breaks every CI run. Left as-is — it was raised and not
actioned.

---

## 4. Endpoints

All under `/api/accountant/`, inside the existing `auth:sanctum` group. The prefix avoids
collision with the Student API (`/api/v1/*`) and the Admin routes.

### Bootstrap + exchange rates — 4
| Method | Path | Backing |
|---|---|---|
| GET | `/system/bootstrap` | real |
| GET | `/settings/exchange-rates` | real |
| PUT | `/settings/exchange-rates` | real |
| GET | `/settings/exchange-rates/history` | real |

### Student financials — 10
| Method | Path | Backing |
|---|---|---|
| GET | `/financials/students` | real |
| POST | `/students` | real |
| POST | `/financials/students/{id}/payments` | real |
| POST | `/financials/students/{id}/adjustments` | real |
| GET | `/reports/students/{id}/statement` | real |
| GET | `/financials/receipts/{id}/print` | real except `receipt_url` (stub) |
| POST | `/attendance/sessions` | real |
| GET | `/certificates` | real |
| PUT | `/certificates/{id}/status` | real |
| POST | `/students/{id}/withdraw` | real |

### Treasury — 6
| Method | Path | Backing |
|---|---|---|
| GET | `/treasury/transactions` | real |
| POST | `/treasury/transactions` | real |
| PUT | `/treasury/transactions/{id}` | 403 by policy — reverse-only |
| POST | `/treasury/transactions/{id}/reverse` | real |
| POST | `/treasury/closures` | real |
| GET | `/treasury/usd-serials` | real |

### Payroll — 7
| Method | Path | Backing |
|---|---|---|
| POST | `/financials/instructors/{id}/payout` | real |
| GET | `/instructors/{id}/timesheet` | real except `hourly_rate` (stub) |
| GET | `/payroll/consolidated` | real |
| POST | `/payroll/consolidated/submit-for-approval` | real |
| POST | `/payroll/advances` | real |
| PUT | `/payroll/advances/{id}/action` | real |
| GET | `/payroll/deductions-log` | real |

### Reports + users — 5
| Method | Path | Backing |
|---|---|---|
| GET | `/reports/financial/summary` | real |
| GET | `/reports/branches/comparison` | real |
| POST | `/reports/export` | stub (`download_url`) |
| GET | `/users` | real — reuses `EmployeeServiceInterface` |
| POST | `/users` | real — reuses `EmployeeServiceInterface` |

---

## 5. Architecture

Follows the established five-role convention.

```
app/Interfaces/Accountant/          ExchangeRateServiceInterface
                                    TreasuryServiceInterface
                                    StudentFinanceServiceInterface
                                    AccountantPayrollServiceInterface
                                    FinancialReportServiceInterface

app/Services/Accountant/            the five concrete services
app/Decorators/Accountant/<Name>/   Cached<Name> + Logged<Name>
app/Http/Controllers/Api/Accountant/
app/Http/Requests/Accountant/
app/Http/Resources/Accountant/
tests/Unit/Services/Accountant/
tests/Feature/Accountant/
```

Every service is bound in `AppServiceProvider::register()` as `Logged(Cached(Base))`.

Everything the accountant owns is created **under `Accountant/` from the start** — never at a
root path to be relocated later. Namespaces track the folders exactly
(`App\Services\Accountant\TreasuryService`, `App\Decorators\Accountant\TreasuryService\CachedTreasuryService`).

What deliberately stays at the root, because it is shared by every role and owned by none:

- `app/Enums/PayrollAdvanceStatus.php` — domain vocabulary, matching all 14 existing enums
- `app/Models/*` — the four new models sit with the rest
- `database/migrations`, `database/seeders`, `database/factories` — no role folders exist there

Secretary code is untouched. `pint` is run only on the paths actually edited, never
`pint app` wholesale.

`GET /users` and `POST /users` are the one reuse: the Accountant controller injects the
existing `EmployeeServiceInterface` and puts an Accountant Resource over it, because
creating an employee is identical work regardless of who asks.

### 5.1 Cache keys

TTL 3600, flat string keys, no Redis tags — matching the existing decorators.

| Key | Invalidation |
|---|---|
| `exchange_rate_current` | `Cache::forget()` on update |
| `exchange_rates_v{n}_page_{p}_{perPage}` | version counter |
| `treasury_txns_v{n}_branch_{b}_page_{p}` | version counter, bumped by any treasury write |
| `student_dues_v{n}_branch_{b}_page_{p}` | version counter |
| `payroll_consolidated_v{n}_{month}_{year}` | version counter |
| `financial_summary_{branch}_{start}_{end}` | TTL only |

`Cache::add()` precedes every `Cache::increment()`, because increment on a missing key lands
on 1 — which equals the read default and would silently skip the invalidation.

**Not cached:** payments, reversals, closures, adjustments, payouts. Writes, and reads whose
staleness would be a correctness bug.

### 5.2 Bug fixed in passing

`PayrollApprovalServiceInterface` declares `approvePayroll(string $domain, int $id): bool`,
but `PayrollApprovalService` implements only `approveMonth(string $monthString): array`.
The class does not satisfy its interface, so resolving it is a fatal error. It is bound at
`AppServiceProvider:172` and survives only because the payroll routes are commented out.
Phase 1 touches payroll, so this is corrected.

---

## 6. Response contract

Envelope `{ status, message, data }`, snake_case keys, real integer IDs.

### Deviations from the Postman collection

These are intentional and must be communicated to the frontend.

| Collection | This API | Reason |
|---|---|---|
| `{ success: true, ... }` flat | `{ status, message, data }` | project-wide envelope |
| `camelCase` | `snake_case` | standing instruction |
| `"STU-8801"`, `"BR-DAMASCUS"` | `8801`, `3` | real primary keys |
| `sypOldRate`, `sypOldAmount`, `actualSYPOld` | removed | currency cancelled |
| `passwordHash` | `password` + `device_name` + `device_uuid` | existing `AuthService` contract |
| `/auth/login` | `/api/login` | already built |
| `{{baseUrl}}/treasury/...` | `/api/accountant/treasury/...` | avoids collision with `/api/v1/*` |
| certificate status `delivered` | `received` | the existing `CertificateRequestStatus` enum spelling |
| attendance `present` | `attended` | the existing `AttendanceStatus` enum spelling |
| `$100` serial always required | per-branch `require_100_dollar_serial` | branches differ |
| `GET /users` returns `role` | returns `job_title` | `employees.job_title` is the real column; roles live in a separate pivot |

### Stub marking

Every stubbed value carries a block comment in the service, in the existing house style:

```php
// ===================================================================
// STUBBED: no table backs this yet.
// TO-DO: rewire once <table> exists.
// ===================================================================
```

Phase 1 stubs, in full: `download_url` on report export, `receipt_url` on receipt print,
`hourly_rate` on the instructor timesheet, and any payroll PDF path — all blocked on
`barryvdh/laravel-dompdf`, which is not in `composer.json`.

---

## 7. Testing

- **Unit** — one test class per service in `tests/Unit/Services/Accountant/`, hitting real
  queries against `RefreshDatabase`.
- **Decorators** — cache-hit, invalidation-on-write, and per-branch key isolation.
- **Feature** — one class per endpoint group asserting status code, envelope and JSON shape.
- **Route coverage** — asserts every registered accountant route resolves its controller and
  every binding resolves through the container. This is the check that caught a lowercase
  `use app\Interfaces\...` typo that `php artisan test` alone missed.
- **Money invariants** — a treasury log and `student_course.paid` never diverge; a reversed
  voucher cannot be reversed twice (enforced by the unique `reversal_of_id`); a closure
  computes discrepancy against the real log sum.

Seeders are extended for the four new tables.

CI runs SQLite, so no MySQL-only SQL.

---

## 8. Out of scope

- Inventory and shipping (Phase 2)
- Courses/batches, audit logs, staff tasks, DB backups, notifications (Phase 3)
- Authorization beyond `auth:sanctum`. The contract marks some endpoints "Admin only"
  (exchange rate update, branch comparison) but the codebase has no policy or middleware
  layer, and the Admin design docs state this is deliberate for now. Role gating is
  documented per endpoint and left unenforced, consistent with the rest of the app.
- PDF and Excel generation, pending `barryvdh/laravel-dompdf`.
