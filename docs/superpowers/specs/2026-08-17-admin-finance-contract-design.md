# Admin "Finanace" contract — design

**Date:** 2026-08-17
**Scope:** 27 endpoints across six Postman folders (Payroll, Cashbox, Reports, Schedule, Receipts, Bonuses), plus the reorganisation of `routes/api.php` into per-role files, plus an inventory of existing access control ahead of the permissions phase.
**Contract source:** Postman collection `Finanace` (`_postman_id 34761162-3efe-408d-b276-a2b1620d1532`), pasted in full by the owner. Where a saved example contradicts convention, **the example wins** — the same rule every prior phase followed.

---

## 1. Decisions taken

Every one of these was ruled on by the owner during brainstorming. They are recorded here because several reverse an earlier phase's decision, and the reversal needs to be findable.

| # | Question | Ruling |
|---|---|---|
| 1 | Six endpoints overlap the shipped Accountant surface. Reuse or reimplement? | **Share the Accountant services.** Admin controllers inject the same services; only the response shaping differs. One definition of "approved", one audit trail. |
| 2 | The contract wants hourly pay; the schema pays per session. | **Hours are real and reported, sessions remain the authority for pay.** See §3. |
| 3 | `total_singular_sessions` / `total_plural_sessions` do not share a name with `plural_session_price` / `dual_session_price`. Which pays which? | **singular → `plural_session_price`; plural → `dual_session_price`.** A reservation with `dual_session = true` counts toward the plural bucket. |
| 4 | How far should the route reorganisation go? | **Split into per-role route files**, no prefix, URLs byte-identical. |
| 5 | Keep the contract's flat URLs? | **Yes** — `/api/getPayroll`, not `/api/admin/getPayroll`. |
| 6 | Where do bonuses live? | **They are commissions.** `commission_rules` + `employee_commission_rule` + `employee_ledgers` already exist; bonuses are ledger rows. |
| 7 | Can the admin edit/delete an auto-earned commission? | **No.** List both, but edit/delete refuse a row carrying a `source_type` with a 422 naming the rule. |
| 8 | Currency for payroll and ledgers? | **SYP-new only.** No currency column, no conversion. The contract's `"currency": "USD"` on bonuses is wrong and is answered `SYP`. |
| 9 | Does SYP-only extend to the cashbox? | **No.** The cashbox keeps `usdBalance` and its USD columns — `main_treasury_logs.paid_usd` and `usd_banknote_serials` are real. Reports switch to SYP to match payroll. |
| 10 | Where does session length come from? | **A new table keyed by language.** Durations are fixed per language institute-wide. |
| 11 | What does `POST /api/cashbox/handover` do? (contract is blank) | **Accountant → admin.** It records the accountant handing cash up into the admin treasury, pairing with `GET /finance/accountant-cashbox` beside it. |
| 12 | Service decomposition? | **Folder-shaped — six services mirroring the Postman folders.** |
| 13 | Decorators? | **Selective.** Cache only stable, expensive reads. |

---

## 2. Schema delta

Two changes. Everything else runs on tables that already exist.

### 2.1 NEW — `language_session_durations`

```
id
language_id      FK languages, UNIQUE, restrictOnDelete
duration_minutes unsignedSmallInteger
timestamps
```

One row per language. The owner's ruling: *"all the sessions have fixed durations based on the language"*.

The join from a session to its duration is
`student_session_reservations.student_course_id → student_course.course_id → courses.language_id → language_session_durations.duration_minutes`.

A language with no row is a **configuration gap, not a payroll failure** — it contributes 0 hours and the service records the omission, the same posture `StudentFinanceService::creditCollectionCommission()` takes toward a missing commission rule. It must never abort a payroll read.

### 2.2 ALTER — `employee_ledgers`

| Column | Type | Why |
|---|---|---|
| `branch_id` | FK branches, nullable | Bonuses scope by branch like everything else. Nullable because existing rows have no branch and must not be destroyed by the migration. |
| `bonus_date` | date, nullable | The contract's `date` is the day the bonus is *granted*, which is not `created_at`. |
| `created_by` | FK employees, nullOnDelete, nullable | Who granted it. Auto-earned rows leave it null. |
| `deleted_at` | softDeletes | `deleteBonus` must be recoverable; this table is money. |

**No `currency` column and no `rate_used`.** Ledgers are SYP-new only (decision 8).

Backfill: `branch_id` is populated from `employees.branch_id` for existing rows where resolvable; `bonus_date` from `created_at::date`. Both stay nullable so the migration cannot fail on a row it can't resolve.

### 2.3 Explicitly NOT added

`teachers.hourly_rate` — considered and rejected. Phase 4 §`refuseHourlyPay` rejected it because it would put `gross_salary` under two authors, and that reasoning survives decision 10: once session durations are known per language, hours are *derived*, so a stored rate would be a second, unreconciled pay model. `hourRate` is computed as `grossTotal ÷ totalHours` and is a **reported** figure, never an input.

The ERD is updated for both changes as part of implementation (81 → 82 tables).

---

## 3. The payroll model

This is the section most likely to be misread later, so it states the model once.

**Pay is per session.** For a teacher in a month:

```
grossTotal = total_singular_sessions × plural_session_price
           + total_plural_sessions   × dual_session_price
```

Those are the columns that exist on `teacher_payrolls` and `teacher_session_prices`, paired per decision 3.

**Hours are derived, not paid.** For the same month:

```
totalHours = Σ (duration_minutes of each ATTENDED session's language) ÷ 60
hourRate   = grossTotal ÷ totalHours          (0 when totalHours is 0)
```

Only sessions with `attended = ATTENDED` count. A `scheduled` row is a booking, not work — the same rule `AccountantPayrollService::timesheet()` already applies, and paying against bookings would pay for lessons never held.

**The response carries both**, because the owner asked for the session breakdown explicitly:

```jsonc
{
  "teacherId": "...", "teacherName": "...",
  "totalHours": 98, "hourRate": 23000,          // derived
  "grossTotal": 2041634, "deductions": 506000, "netSalary": 1535634,
  "currency": "SYP",
  "sessions": {                                  // owner-requested, beyond the contract
    "singular": { "count": 12, "unitPrice": 12000, "total": 144000 },
    "dual":     { "count": 30, "unitPrice": 20000, "total": 600000 }
  }
}
```

`getPayrollDetails` adds `dailyLogs`, one row per date in the month that has at least one attended session, with `hours` and `dailyTotal` computed the same way. Days with no session are omitted rather than returned as zeros — the contract shows a zero row (`2025-11-03`, `hours: 0`), so **zero-rows for dates inside the period that had a scheduled-but-unattended session are kept**, and dates with nothing at all are dropped.

`teacher_payrolls` has no `hours` column and never gains one. Every figure above is computed at read time.

---

## 4. Architecture

### 4.1 Services — folder-shaped (decision 12)

Admin convention: one interface per domain with several methods, Eloquent, models/paginators returned, controller shapes via a Resource.

| Service | Interface | Endpoints |
|---|---|---|
| `Services\Admin\AdminPayrollService` | `Interfaces\Admin\AdminPayrollServiceInterface` | 4 |
| `Services\Admin\CashboxService` | `Interfaces\Admin\CashboxServiceInterface` | 4 |
| `Services\Admin\ReportsService` | `Interfaces\Admin\ReportsServiceInterface` | 9 |
| `Services\Admin\ScheduleService` | `Interfaces\Admin\ScheduleServiceInterface` | 4 |
| `Services\Admin\AdminReceiptService` | `Interfaces\Admin\AdminReceiptServiceInterface` | 2 |
| `Services\Admin\BonusService` | `Interfaces\Admin\BonusServiceInterface` | 4 |

`ReportsService` carries reports, complaints and announcements because the Postman folder does. This is a known cost of decision 12 and is called out so the permissions phase can split its methods across three permission groups without being surprised.

Six controllers under `Http\Controllers\Api\Admin\`. **Controllers never touch Eloquent** — they inject the interface, and every one is registered in `AppServiceProvider::register()`. A service that isn't registered there fails to resolve.

### 4.2 Reuse of Accountant services (decision 1)

| Admin endpoint | Delegates to |
|---|---|
| `POST /approvePayrollReport/{reportId}` | `AccountantPayrollService::approve()` on `payroll_periods` |
| `POST /confirmPayrollFund/{reportId}` | `AccountantPayrollService::confirmFunds()` |
| `GET /getRegistrationReceipts` | `RegistrationReceiptService` read |
| `POST /sendRegistrationReceipt` | new write on `registration_receipts` (the accountant *collects*; this is the missing *send* side) |
| `GET /getInventoryReports` | `InventoryService` stock/operations reads |
| `GET /finance/accountant-cashbox` | `TreasuryService` main-treasury read |

`{reportId}` in the two payroll routes is the `payroll_periods` id. The contract's own example response returns `{month, year, status, approvedAt}`, confirming it addresses a period and not a per-record row.

**This answers Phase 4's headline open item.** Those two operations were built unguarded with a note that the contract described them as the manager's (`من المدير`). This contract puts them on the Admin surface, which is the confirmation that they are the manager's. They stay unguarded *at the route* until the permissions phase, and that phase is where the guard belongs.

### 4.3 Routes

`RouteServiceProvider::boot()` currently loads one file. It will load five, each `Route::middleware('api')->prefix('api')`:

```
routes/api.php        public login/register, the JMeter dump, the disabled payroll block
routes/admin.php      the existing flat Admin routes + these 27
routes/accountant.php the accountant/ prefix group
routes/student.php    the v1/ prefix group
routes/secretary.php  the Secretary block, moved verbatim
```

URLs are byte-identical before and after: each role file opens its own `Route::middleware('auth:sanctum')->group(...)` with **no prefix**. `php artisan route:list` must be identical modulo ordering, and that is the acceptance test for the split.

### 4.4 The Secretary guards

The split trips both guards deliberately built to protect a teammate's code:

- `test_secretary_code_is_byte_identical_to_its_baseline` fails on any path containing "secretary" appearing in a diff against the baseline — a *new* `routes/secretary.php` counts as one.
- `test_the_secretary_lines_of_the_route_file_are_unchanged` reads those lines specifically out of `routes/api.php`.

Both are **updated to follow the move, not weakened**: the first compares file *contents* across the rename, the second reads the Secretary lines from wherever they now live. The assertion — not one byte of Secretary logic changes — is preserved exactly. The owner approved the move knowing this.

### 4.5 Caching (decision 13)

Project rules: TTL 3600, flat string keys, no tags, every key carries its branch. Page number comes from `request()->integer('page', 1)`.

| Decorated | Key | Invalidation |
|---|---|---|
| `getReportsOverview` | `admin_reports_overview_{branchId}` | none — recomputed on TTL |
| `getFinancialReports` | `admin_financial_reports_{branchId}_page_{p}_{perPage}` | none |
| `getInventoryReports` | `admin_inventory_reports_{branchId}_{filter}_page_{p}_{perPage}` | none |
| `getAnnouncements` | `admin_announcements_v{n}_{branchId}` | `Cache::increment` on add/edit/delete |
| `getHolidays` | `admin_holidays_v{n}_{branchId}_page_{p}_{perPage}` | `Cache::increment` on add |

Version counters follow the established shape: `Cache::add($key, 1, 3600)` **before** `Cache::increment($key)`, inside `DB::afterCommit()`.

**Not cached, deliberately:** the cashbox (a stale balance is a money bug, not a slow page), payroll approval (a write ladder), the schedule (date-keyed, changes hourly), receipts, and bonuses.

Every service gets the `Logged` decorator. Decorators live in `app/Decorators/Admin/<ServiceName>/`.

---

## 5. Endpoint contracts

All responses are `{ status, message, data }` assembled in the controller. Messages are reproduced **verbatim** from the collection, typos included.

### 5.1 Payroll

| Method | URL | Notes |
|---|---|---|
| GET | `/getPayroll?month=Nov-2025&role=Teacher` | `month` is the project's `M-Y` form parsed with `Carbon::createFromFormat`. `role` ∈ `Teacher` \| `Employee`; Teacher reads `teacher_payrolls`, Employee reads `employee_payrolls`. Paginated 10/page, with the `pagination` block nested **inside** `data` alongside `items` and `totals`, per the example. `totals` sums the whole filtered set, computed from a `clone`d query before pagination — the shape `PayrollService` already uses. |
| GET | `/getPayrollDetails/{teacherId}?month=NOV-2025` | Note the example sends `NOV-2025` uppercase where the list sends `Nov-2025`. Parsing is case-insensitive. `period` echoes as `"NOV 2025"` — space, not hyphen — per the example. |
| POST | `/approvePayrollReport/{reportId}` | Delegates to the Accountant ladder. Message interpolates the month: `"Payroll report for August 2026 approved successfully."` |
| POST | `/confirmPayrollFund/{reportId}` | Delegates. Returns `{reportId, status: "Fund Confirmed", confirmedAt}`. |

`viewUrl` in each list item is built from `config('app.url')`, not the contract's literal `api.schoolplatform.com`.

**Visibility lock.** `PayrollService` already hides `status = 'draft'` from admins. That lock is preserved here: `getPayroll` never returns draft rows.

### 5.2 Cashbox

| Method | URL | Notes |
|---|---|---|
| GET | `/getCashbox` | The admin's own `admin_treasuries` + `admin_treasury_logs`. `summary.currentBalanceSYP` from the treasury row; `usdBalance` from USD holdings; `todayTransactionsCount` from logs dated today. Each item maps `transaction_type` to the contract's four-column split (`receiptsSYP`/`receiptsUSD`/`paymentsSYP`/`paymentsUSD`), three of which are null on any given row. |
| POST | `/addTransaction` | `transactionType` ∈ `Receipt` \| `Payment` → `TreasuryLogType::INCOME` \| `EXPENSE`. Writes one `admin_treasury_logs` row and moves `admin_treasuries.balance` in the same `DB::transaction`. |
| POST | `/cashbox/handover` | Contract is blank; per decision 11 this records the accountant handing cash up to the admin. Debits the main treasury, credits the admin treasury, one log row on each side, one transaction. Amount and source are taken from the request body this spec defines: `{amount, currency, description}`. **Flagged as inferred** — see §8. |
| GET | `/finance/accountant-cashbox` | Same shape as `/getCashbox`, read against the branch's `main_treasuries` (the accountant's) instead of the admin's. Read-only. |

### 5.3 Reports

| Method | URL | Notes |
|---|---|---|
| GET | `/getReportsOverview` | Four cards + two 12-month charts, all computed. `totalStudents` counts `students`; `activeCourses` counts courses with a live batch; `totalTeachers` counts `teachers`; `totalRevenue` sums `main_treasury_logs` INCOME for the month. `percentageChange` compares against the prior month; when the prior month is 0 the change is reported as 0, not infinity. Charts group by month over the trailing 12. **Currency is SYP**, not the contract's USD (decision 9). |
| GET | `/getFinancialReports` | One row per month: `revenue` (INCOME), `expenses` (EXPENSE), `profit` (difference), from `main_treasury_logs`. `reportId` is synthesised as `fin-YYYYMM`. SYP. |
| GET | `/getInventoryReports?filter=Monthly` | `filter` ∈ `Daily` \| `Weekly` \| `Monthly` \| `Yearly`, default `Monthly`. `quantity` is current stock; `change` is the signed net movement over the window from `inventory_operations`, rendered with an explicit sign (`"+20"`, `"-5"`); `status` is `Available` \| `Low Stock` \| `Out of Stock` derived from the stock level. |
| GET | `/getComplaints` | Reads `complaints`. `userName` is the complainant's full name built explicitly — **`User` has no `name` column**. `status` maps the enum (`pending`/`investigating`/`resolved`/`dismissed`) to the contract's Title Case. |
| PATCH | `/resolveComplaint/{id}` | Sets `status`, `resolved_by` (the acting employee), `resolved_at`. Message: `"Complaint status updated to resolved."` |
| GET | `/getAnnouncements` | `announcements` has `branch_id` **nullable** for institute-wide posts, so the read returns the caller's branch **plus** the global rows. `status` is `Active`/`Inactive` derived from soft-delete state and date. No `pagination` in the example — the response has `items` only, and that is honoured. |
| POST | `/addAnnouncement` | Sets `admin_id` from the caller. |
| PUT | `/editAnnouncement/{id}` | |
| DELETE | `/deleteAnnouncement/{id}` | Soft delete — the table has `softDeletes` for exactly this. |

### 5.4 Schedule

| Method | URL | Notes |
|---|---|---|
| GET | `/getScheduleSessions?date=YYYY-MM-DD` | Returns the branch's teachers plus that day's sessions. `startTime` is `session_date`'s time; `endTime` is `startTime + duration_minutes` from §2.1. `courseCode` is synthesised from language + level (`ENG-B1`); there is no code column. |
| GET | `/getAppointments` | Reads `manager_appointments`. `name` ← `appointer_name`, `time` ← `appointment_hour`. `type` is hardcoded `"Interview"` — the table has no type column and every contract example says Interview. Recorded in §8. |
| GET | `/getHolidays` | `holidays` carries `start_date`/`end_date`; the contract shows a single `date`. A single-day holiday returns its `start_date`; a multi-day holiday returns one item per day it spans, so the calendar renders correctly. |
| POST | `/addHoliday` | The contract sends one `date`; it is written to both `start_date` and `end_date`. |

### 5.5 Receipts

| Method | URL | Notes |
|---|---|---|
| GET | `/getRegistrationReceipts` | Reads `registration_receipts`. **The contract example has a trailing-comma syntax error and no `pagination` block** — the response is `items` only. `receivedAmount` ← `paid_amount_usd`, `totalDue` ← `total_amount_usd`, `dueDate` ← `next_due_date`, `status` Title-Cased from the enum. |
| POST | `/sendRegistrationReceipt` | The missing write side. The contract addresses the student by **name** (`"Maya Abo Dehn"`) and the course by **name** (`"English B1"`), not by id. Both are resolved to a live `student_course` row; **an ambiguous or unmatched name is a 422, never a guess** — creating a receipt against the wrong student is a money error. `code` is generated `REC-{id}`. Status starts `Pending`. |

### 5.6 Bonuses

| Method | URL | Notes |
|---|---|---|
| GET | `/getBonuses` | Lists **all** `employee_ledgers` rows for the branch — auto-earned commissions and hand-granted bonuses alike (decision 7), so the totals match payroll. `employeeName` built explicitly; `role` from `employees.job_title`. `reason` ← `description`. `currency` is `"SYP"` (decision 8), overriding the contract's USD. `date` ← `bonus_date`, falling back to `created_at`. |
| POST | `/addBonus` | Writes a ledger row with `created_by`, `bonus_date`, `branch_id`, and **no** `source_type` — that absence is what marks it hand-granted. |
| PUT | `/editBonus/{id}` | **422 if the row has a `source_type`**, with the message naming the rule that earned it. |
| DELETE | `/deleteBonus/{id}` | Same 422 guard. Soft delete. |

`editUrl`/`deleteUrl` in `actions` are built from `config('app.url')`.

**Payroll linkage.** A month's bonuses sum into `teacher_payrolls.bonus` / `employee_payrolls.total_commissions` when payroll is generated. This spec does **not** retro-apply bonuses to already-generated payroll rows; a bonus granted after generation lands in the next month. Recorded in §8.

---

## 6. Branch scoping

`BelongsToBranch` filters reads on 17 models by the authenticated user's `employee.branch_id`. Two properties matter here and are easy to get wrong:

- **It is read-side only.** There is no `creating` hook. Every insert in this phase sets `branch_id` explicitly or fails on the NOT NULL constraint.
- **`users` has no `branch_id`.** Anything keyed off `User` is institute-wide by necessity.

Where a service needs the branch explicitly, the controller derives it via the `InstituteController::branchId()` pattern — `$request->user()->employee?->branch_id`, answering 403 `"Your account is not linked to a branch."` when null. That pattern is reused, not reinvented.

`announcements.branch_id` is nullable by design (global posts) and is the one read in this phase that deliberately returns rows outside the caller's branch.

---

## 7. Access-control inventory — input to the next phase

The owner asked for this scan explicitly, to prepare for permissions seeders and middleware. **The finding is that almost nothing exists.**

| Location | State |
|---|---|
| `app/Http/Middleware/` | Stock Laravel only — `Authenticate`, `TrimStrings`, `TrustProxies`, … **Zero** custom middleware. |
| `app/Http/Kernel.php` | `$middlewareAliases` holds only framework defaults. No `role`, `permission` or `can` alias. |
| `app/Http/Requests/` | 71 files. **One** has a real `authorize()`: `Admin/CreateStudentNoteRequest` → `$user && $user->employee && $user->roles()->where('name','admin')->exists()`. The other 70 `return true`. |
| Controllers | **One** inline check: `Admin/StudentController::blacklist` — the identical expression, copy-pasted. |
| Placeholder | `Admin/StoreLanguageRequest::authorize()` carries the comment *"Set to true for now, handle authorization via middleware/roles"* — an intent nobody acted on. |
| Route level | `auth:sanctum` and nothing else. The Secretary routes have even that commented out. |

**Two role checks in the entire application**, both duplicating one expression, both hardcoding the literal string `'admin'`.

What *is* enforced everywhere is **branch tenancy**, not authorization: the `BelongsToBranch` global scope plus hand-written 403s inside the Accountant services. These are orthogonal — a permission layer answers *"may this role do this?"*, the branch scope answers *"whose rows are these?"*. **The permissions phase must not conflate them**, or a correctly-permissioned admin will start reading another branch's money.

The tables are ready and seeded: `roles`, `permissions`, `role_user`, `permission_role`, seeded by `AuthorizationSeeder`. The models exist. There is no policy layer, no `Gate` registration, and no middleware — so the next phase builds on a clean slate rather than unwinding a legacy scheme. The two existing checks are the only call sites to migrate.

**Consequence for this phase:** these 27 endpoints ship behind `auth:sanctum` only, like every endpoint before them. The manager-only operations (§4.2) are the sharpest case and are recorded as the top open item.

---

## 8. Open items and unproven behaviour

| # | Item |
|---|---|
| 1 | **The payroll ladder is not role-gated.** `approvePayrollReport` and `confirmPayrollFund` can be called by any authenticated user with a branch. The contract describes them as the manager's. This is the headline item for the permissions phase. |
| 2 | `POST /cashbox/handover` has **no contract at all** — no body, no response. Its direction (accountant → admin), its request body, and its response shape are all inferred from the adjacency of `GET /finance/accountant-cashbox`. Expect it to be reshaped. |
| 3 | `getAppointments.type` is hardcoded `"Interview"`. `manager_appointments` has no type column. Either the column is missing or the field is decorative. |
| 4 | Bonuses granted after a payroll row is generated do not retro-apply to it. Whether that is correct is a policy question nobody has answered. **Narrowed during implementation:** the read side is settled — `getBonuses` lists auto-earned rows alongside hand-granted ones so the totals reconcile with payroll, and `editBonus`/`deleteBonus` refuse any row carrying a `source_type`. What is still open is only whether a late bonus should reopen an already-generated payroll row. |
| 5 | `getReportsOverview`'s `activeCourses.newThisWeek` and `totalTeachers.newJoined` are computed from `created_at`, which is a proxy for "joined" and not the same thing if staff are backfilled. |
| 6 | A language with no `language_session_durations` row contributes 0 hours. Seeding every language is an operational prerequisite, not a code fix. |
| 7 | The contract's `getRegistrationReceipts` example is **syntactically invalid JSON** (trailing comma, missing `pagination`). Shaped per the valid reading; worth confirming with the frontend. |
| 8 | **RESOLVED 2026-08-17 by the owner.** `receivedAmount` on `sendRegistrationReceipt` is money still to be **COLLECTED**, not money already taken: the send writes `required_now_usd = receivedAmount` and `paid_amount_usd = 0`, and the accountant's `POST /accountant/registration/receipts/{id}/collect` is what moves it. Read the wording of item 4's old "received" framing with that in mind — the field name is the contract's and it says the opposite of what it does. |
| 9 | **NEW.** `StoreCashboxTransactionRequest` accepts `currency: USD`, but `admin_treasury_logs` has **no `paid_usd` column** — the table carries one SYP-new amount. A USD transaction therefore stores its **nominal** amount against a SYP balance, unconverted: send 100 USD and the drawer moves by 100 SYP. Either the column is missing or `USD` should be dropped from the rule; both are schema decisions and neither was made in this phase. No conversion was invented, because a wrong rate is worse than an obvious mismatch. |
| 10 | **NEW.** `announcements` has no `date` column. The contract's `date` is stored as — and read back from — `created_at`, so editing an announcement's date is not possible in the current schema (the write accepts the field and the value lands nowhere else). `status` is likewise accepted on write and **ignored**: it is derived in `AnnouncementResource` from the soft-delete state and the date. Both fields stay in the FormRequest rules so an illegal value is refused rather than silently dropped. |
| 11 | **NEW, pre-existing model bug, deliberately untouched.** `Announcement::admin()` declares `belongsTo(Employee::class)`, but the `admin_id` column is constrained to **`users`**. The relation therefore resolves an employee row by a user id and returns the wrong person, or nothing. Nothing in this phase's code path reads it — the resources build the author name from the user side — so it was left exactly as found rather than fixed under an unrelated commit. |
| 12 | **NEW.** An off-ladder payroll transition through `approvePayrollReport` / `confirmPayrollFund` answers **409, not 422**: the refusal comes from `AccountantApiException::conflict()` in the delegated Accountant service, and delegation was the point (§4.2). Any frontend that treats 422 as "the only validation-ish failure" will mis-handle it. Related: the real enum case names on `payroll_periods.approval_status` are `PAYROLL_APPROVED` and `FUNDS_SENT_NOTIFICATION` — there is no `APPROVED` and no `FUNDS_SENT`. |
| 13 | **NEW, documentation.** The live ERD is `/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current/Management - komy- v2 - Copy.drawio`, now **82 tables** with this phase's two changes drawn. **`erd.xml` in the repo is a stale 2024 export and is NOT the ERD** — reading it as one is how a phase ends up planning against tables that no longer look like that. |

---

## 9. Testing

Feature tests per domain, hitting real routes with a Sanctum-authenticated employee. The behaviours that guard money get direct tests rather than incidental coverage:

- `sendRegistrationReceipt` refuses ambiguous or unmatched student/course names (422, nothing written).
- `editBonus`/`deleteBonus` refuse an auto-earned ledger row.
- `addTransaction` moves the treasury balance and the log row together, or neither.
- `/cashbox/handover` debits and credits exactly once.
- Payroll gross equals `singular × plural_price + plural × dual_price`, and `hourRate × totalHours` reconciles to it.
- Draft payroll rows stay invisible.

A route-coverage test pins all 27 URIs by name, in the shape of `AccountantRouteCoverageTest`. The route split is verified by asserting `php artisan route:list` is unchanged modulo ordering.

**Constraint: every query must run on SQLite as well as MySQL** — CI exports `DB_CONNECTION=sqlite`. No MySQL-only SQL.
