# Admin Role — Library, Finance & Settings

**Date:** 2026-08-02
**Scope:** Postman collection `1-Admin`, folders `7-Finanace`, `8-Library`, `10-Settings`
**Status:** Approved design, ready for implementation planning

---

## 1. Context

The Admin collection's folders `1-Auth` through `5-Staff` are implemented. Work resumes at `6-Tasks`
and continues through the end of the collection.

| Folder | Disposition |
|---|---|
| `6-Tasks` | **Deferred.** No tables exist; the task model touches Secretary and Teacher flows that aren't designed yet. |
| `7-Finanace` | **Stubbed.** 3 endpoints built end-to-end, returning contract values hardcoded. No DB reads — financial data is frozen until the Accountant ERD exists. |
| `8-Library` | **Built for real.** 5 endpoints, 2 new tables, real file uploads. |
| `9-Reports` | **Empty.** No requests documented; nothing to build. |
| `10-Settings` | **Built for real.** 9 of 11 endpoints, 1 migration. |

**17 endpoints, 3 migrations.**

Every contract is the `*-CONTRACT-Success` example saved on the corresponding Postman request.
Where a saved request URL contradicts its example (several are copy-paste leftovers pointing at
`/api/finance/invoices` or `/api/CheckOut/buy-distributed/1`), the example wins.

### Decisions taken during design

| Decision | Choice |
|---|---|
| Authorization | `auth:sanctum` only. No role/permission gating — deferred to a later discussion. |
| Media storage | Files stored on the `public` disk; the DB holds the URL. Not BLOBs, not external hosting. |
| Identifiers | Contract codes (`tst-2026003`, `usr-2026101`, `INV-001`) are satisfied with the table's primary key. |
| Route naming | The Postman request name, camelCased, minus "Copy". |
| Financial/inventory data | Hardcoded with `TO-DO: until we make the table for (matter)`. |
| Change Password / OTP | Out of scope — no OTP storage and no WhatsApp provider. |
| Institute information | Stored by extending `branches`; "the institute" = the admin's own branch. |

---

## 2. Endpoints

All routes live inside the existing `Route::middleware('auth:sanctum')` group in `routes/api.php`.

### 8-Library

| Method | Route | Success |
|---|---|---|
| GET | `/api/getAllLanguagesFiles` | 200 |
| GET | `/api/getAllPlacementTestFiles` | 200 |
| POST | `/api/addTestFile` | 201 |
| PUT | `/api/editTestFile/{id}` | 201 |
| DELETE | `/api/deleteTestFile/{id}` | 200 |

`getAllLanguagesFiles` returns pagination as a **root-level sibling** of `data`:

```json
{ "status": true, "message": "...", "data": [ { "fileCode": 1, "fileName": "Grammar.pdf",
  "fileType": "PDF", "sizeBytes": 2097152, "uploadDate": "2026-05-01T08:00:00Z",
  "language": "English", "downloadUrl": "..." } ],
  "pagination": { "totalItems": 142, "pageSize": 10, "currentPage": 1,
                  "totalPages": 15, "nextPageUrl": "..." } }
```

`getAllPlacementTestFiles` nests it **inside** `data` instead:

```json
{ "status": true, "message": "...", "data": {
    "items": [ { "testId": 1, "testName": "English Test", "language": "English",
                 "questionCount": 20, "durationMinutes": 30, "status": "Active",
                 "actions": { "viewUrl": "...", "editUrl": "...", "deleteUrl": "..." } } ],
    "pagination": { "totalItems": 45, "pageSize": 10, "currentPage": 1,
                    "totalPages": 5, "nextPageUrl": "..." } } }
```

Both shapes are reproduced exactly as documented; they are not normalized to match each other.

`addTestFile` / `editTestFile` accept `multipart/form-data`:
`testName`, `language`, `questionCount`, `durationMinutes`, `testFile`, `answerFile`, `mediaFile`.

**`language` is a name string ("English"), not an id.** It is validated with `exists:languages,name`
and resolved to `language_id` inside the service. `editTestFile` returns **201**, per its example.

**`status` is not a request field.** The contract's multipart body never sends it, though the
response carries `"status": "Active"`. New tests are therefore created as `Active`; the column exists
so the value can change later, but no documented endpoint sets it.

On `editTestFile`, all three file fields are **optional** — each uploaded file replaces its
counterpart and the old one is deleted; omitted files are left untouched.

**Page sizes** follow each contract's own example: 10 for `getAllLanguagesFiles`,
`getAllPlacementTestFiles` and `getAllRemovedUsers`; 8 for `getAllInvoices`; 20 for `getSalaries`.
All timestamps (`uploadDate`, `lastUpdateDate`) are ISO-8601 UTC, e.g. `2026-05-01T08:00:00Z`.

### 7-Finanace (stubbed)

| Method | Route |
|---|---|
| GET | `/api/getAllInvoices` |
| GET | `/api/getSalaries` |
| PATCH | `/api/editSalary/{employeeId}` |

`getSalaries` accepts `page`, `limit`, `search`, `branchId`, `role`, `sortBy` query parameters —
validated and accepted, but ignored while the response is hardcoded.
`editSalary` accepts `{amount, currency}`. Every stubbed value carries a `TO-DO` comment naming the
table it waits on: invoices, or employee salaries.

### 10-Settings

| Method | Route |
|---|---|
| GET | `/api/getPersonalInformation` |
| POST | `/api/updatePersonalInformation` |
| POST | `/api/updateAvatar` |
| GET | `/api/getInstituteInformation` |
| PUT | `/api/updateInstituteInformation` |
| GET | `/api/getInstituteWorkingHours` |
| PUT | `/api/editInstituteWorkingHours` |
| GET | `/api/getAllRemovedUsers` |
| POST | `/api/activateRemovedUser/{id}` |

Working hours use a numeric `dayOfWeek` where **0 = Sunday**, while `App\Enums\DayOfWeek` is a
string-backed enum starting at Monday. The Resource maps between them; no schema change.

`updateAvatar` takes `multipart/form-data` with a single `avatar` file.

---

## 3. Schema changes

### `add_institute_details_to_branches_table`

```php
$table->string('email')->nullable()->after('phone');
$table->string('landline_number')->nullable()->after('email');
$table->string('address')->nullable()->after('landline_number');
$table->text('description')->nullable()->after('address');
```

`branches.name` serves `instituteName`; `branches.phone` serves `mobileNumber`.

### `create_placement_tests_table`

```php
$table->id();
$table->string('test_name');
$table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
$table->unsignedInteger('question_count');
$table->unsignedInteger('duration_minutes');
$table->enum('status', PlacementTestStatus::values());   // Active | Inactive
$table->string('test_file', 2048);
$table->string('answer_file', 2048)->nullable();
$table->string('media_file', 2048)->nullable();
$table->timestamps();
$table->softDeletes();
```

### `create_library_files_table`

```php
$table->id();
$table->string('file_name');
$table->enum('file_type', LibraryFileType::values());    // PDF | Audio | Video
$table->unsignedBigInteger('size_bytes');
$table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
$table->string('path', 2048);
$table->timestamps();
$table->softDeletes();
```

Neither table carries `branch_id` — the library and its placement tests are institute-wide, matching
the existing `about_us_sections` precedent. `BelongsToBranch` is therefore not applied to either
model.

Two new enums in `app/Enums/`, used by both the migrations and the FormRequest rules:
`PlacementTestStatus` (`Active`, `Inactive`) and `LibraryFileType` (`PDF`, `Audio`, `Video`).

---

## 4. Architecture

The project's layering is fixed and this slice follows it without deviation:

`routes/api.php` → **Controller** → (**FormRequest** validates) → **Interface** (constructor-injected)
→ **Service** (business logic + DB, returns all queried columns) → **Resource** (shapes output).
Interface→service bindings live in `AppServiceProvider::register()`.

### Services

| Interface — `app/Interfaces/AdminInterfaces/` | Service — `app/Services/` | Methods |
|---|---|---|
| `LibraryFileServiceInterface` | `LibraryFileService` | `getAllLanguagesFiles` |
| `PlacementTestServiceInterface` | `PlacementTestService` | `getAllPaginated`, `create`, `update`, `delete` |
| `FinanceServiceInterface` | `FinanceService` | `getAllInvoices`, `getSalaries`, `editSalary` |
| `ProfileServiceInterface` | `ProfileService` | `getPersonalInformation`, `updatePersonalInformation`, `updateAvatar` |
| `InstituteServiceInterface` | `InstituteService` | `getInstituteInformation`, `updateInstituteInformation` |
| `WorkingHoursServiceInterface` | `WorkingHoursService` | `getWorkingHours`, `editWorkingHours` |
| `RemovedUserServiceInterface` | `RemovedUserService` | `getAllRemovedUsersPaginated`, `activate` |

Placement tests and library files are separate services: one is read-only, the other is
CRUD-with-uploads, and merging them would give one service a cache half its methods can't use.

### Controllers

`LibraryController` (5 endpoints, 2 services) · `FinanceController` (3) · `ProfileController` (3) ·
`InstituteController` (4 — institute info and working hours) · `RemovedUserController` (2).

### Shared infrastructure

`FileStorageServiceInterface` → `FileStorageService`, used by all four upload paths
(`testFile`, `answerFile`, `mediaFile`, `avatar`):

```php
public function store(UploadedFile $file, string $folder): string;  // returns public URL
public function delete(string $url): bool;
```

It gets an interface and a binding like every other service, but **no decorators** — it is
infrastructure, not business logic.

### Decorators (AOP)

Every business service is wrapped `Logged(Cached(Base))`, assembled in `AppServiceProvider` exactly
like the existing `CourseServiceInterface` binding. One folder per service under `app/Decorators/`,
mirroring `app/Decorators/CourseService/`. 14 decorator classes.

**Cache invalidation.** `CachedCourseService` wraps a read-only service and never invalidates. Five
of these seven services have writes, so stale reads would be a real defect. `CACHE_DRIVER=file`, and
**the file driver does not support cache tags**, so `Cache::tags()->flush()` is unavailable.

A version-key strategy is used instead, which works on every driver:

```php
// read
$version = Cache::get('placement_tests_version', 1);
return Cache::remember("placement_tests_v{$version}_page_{$page}", 3600,
    fn () => $this->innerService->getAllPaginated($page, $perPage));

// any write
$result = $this->innerService->create($data);
Cache::increment('placement_tests_version');   // orphans every old page key at once
return $result;
```

| Service | Key | Invalidation |
|---|---|---|
| `PlacementTestService` | `placement_tests_v{n}_page_{n}` | version increment on create/update/delete |
| `RemovedUserService` | `removed_users_v{n}_page_{n}` | version increment on activate |
| `LibraryFileService` | `library_files_page_{n}` | none needed — no writes |
| `ProfileService` | `profile_{userId}` | `Cache::forget()` on update/avatar |
| `InstituteService` | `institute_info_{branchId}` | `Cache::forget()` on update |
| `WorkingHoursService` | `working_hours_{branchId}` | `Cache::forget()` on edit |
| `FinanceService` | `finance_invoices`, `finance_salaries` | trivial (stubbed data) |

### Data flow — `POST /api/addTestFile`

1. Route (inside `auth:sanctum`) → `LibraryController@addTestFile`
2. `AddTestFileRequest` validates: `testName` required string; `language` `exists:languages,name`;
   `questionCount` / `durationMinutes` required integer min 1; `testFile` required file with mime and
   size limits; `answerFile` / `mediaFile` nullable files. (`status` is not submitted — see §2.)
3. Controller calls `PlacementTestServiceInterface::create(...)` → resolves to
   `LoggedPlacementTestService` (logs, times) → `CachedPlacementTestService` (passes the write
   through, bumps the version key) → `PlacementTestService`
4. Service opens `DB::transaction`, resolves `language` → `language_id`, calls
   `FileStorageService::store()` per present file, inserts the row, returns the **full model**
5. `PlacementTestResource` shapes the contract fields and builds `actions` with `url()`
6. Controller returns `{status, message, data}` with **201**

---

## 5. Error handling

Handled per-controller with try/catch, following `LanguageController`'s existing style.
`app/Exceptions/Handler.php` is not modified.

| Case | Response |
|---|---|
| Missing/invalid token | 401 from `auth:sanctum` |
| Validation failure | 422, Laravel default `{message, errors}` |
| `findOrFail` miss | 404 `{status: false, message}` |
| Admin has no employee profile / no branch | 403 `{status: false, message}` |
| Storage write failure | 500 `{status: false, message}` |

**Compensating deletes.** The filesystem is not transactional. `PlacementTestService::create` and
`::update` collect each stored path as they go; if the DB write throws, the catch block deletes every
file already written before re-throwing. Without this, each failed insert leaves up to three orphans
on disk.

**Delete semantics.** `deleteTestFile` soft-deletes the row and **keeps** the physical files so a
restore isn't left pointing at nothing. A `forceDeleted` model event removes them permanently.

---

## 6. Seeders

New, registered in `DatabaseSeeder` after `LanguageSeeder` (both new tables have a `language_id` FK):

- `PlacementTestSeeder`
- `LibraryFileSeeder`
- `OperatingHourSeeder` — **required**; `getInstituteWorkingHours` returns nothing without 7 rows
  per branch, and no seeder for that table exists today

Modified:

- `BranchSeeder` — fills the four new institute columns
- `UserSeeder` — adds soft-deleted users so `getAllRemovedUsers` returns real rows, and
  `profile_image` values so avatars aren't uniformly null
- Any seeder touching `users` — `middle_name` is `NOT NULL` with no default and must be supplied

---

## 7. Tests

`tests/Unit/Services/` — one file per service, all 15 (8 existing + 7 new).
`tests/Unit/Decorators/` — the 7 new `Cached*` decorators, where the version-key invalidation is the
logic most likely to break.

Services that talk to Eloquent use `RefreshDatabase`; they are integration tests in everything but
location, because mocking Eloquent would test nothing of value. The decorator tests are true units —
the inner interface is mocked with Mockery to assert delegation, cache hit/miss, and version
increments.

Tests must pass on **MySQL locally and SQLite in CI**.

### Existing defects fixed as part of this slice

Both block honest tests for services already in the codebase:

1. **`EmployeeService::createEmployee`** — `DB::beginTransaction(function () {...})` takes no
   arguments, so the closure never runs and no rows are written while the method still returns
   `true`. Fix: use `DB::transaction()`, drop the non-existent `user_name` / `role_id` columns from
   the `User::create()` payload, and attach the role through the `role_user` pivot.
2. **`User::$fillable`** — lists `firstname`, `lastname`, `username`; the table has `first_name`,
   `last_name` and no username column, so those values are silently dropped on mass-assign. This is a
   prerequisite for fix #1.
3. **`HomePageService::getMonthlyStudentRegistrations`** — `DATE_FORMAT(...)` is MySQL-only, so its
   test passes locally and fails on SQLite in CI. Fix: a driver-portable date expression.

---

## 8. Out of scope

- `6-Tasks` — deferred pending table design across Admin/Secretary/Teacher
- `9-Reports` — no documented requests
- Change Password + Enter OTP — no OTP storage, no WhatsApp provider
- Announcements, holidays, treasury, financial and inventory reports
- Role/permission enforcement
- Any endpoint not documented in the Postman collection

### Known gaps carried forward

- **No "remove user" endpoint is documented** — this slice lists and reactivates removed users, but
  nothing soft-deletes one. FR 1.5 asks for both directions.
- **`downloadUrl`, `previewUrl`, `viewUrl` and `changePasswordUrl`** appear only inside `actions`
  blocks; none has a documented request. They are emitted as URL strings without routes behind them.
  `downloadUrl` points directly at the file's public storage URL.
- **No upload endpoint for language files** — the Admin collection only reads them (adding files is a
  Secretary requirement, FR 4.3–4.6), so `library_files` is populated by seeder only.
- **`getAllRemovedUsers` is not branch-scoped** — `users` has no `branch_id` (only `employees` does),
  so removed users are returned across all branches.
- **Four unreviewed defects** left untouched: role-name casing in `StudentController::blacklist`
  (`'admin'` vs seeded `'Admin'`, fails on SQLite); three Secretary routes with `auth:sanctum`
  commented out; `SecretaryGetAllStudentsService` aliasing `users.first_name` as `full_name`.
