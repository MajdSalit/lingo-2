# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

"Lingo" / Linguaphone — a Laravel 10 (PHP 8.1+) **JSON API backend** for a multi-branch language institute (students, teachers, courses, sessions, library, payroll, treasury, reports). There is no frontend: `resources/` is the untouched Laravel skeleton and all work happens under `app/`, `routes/api.php`, and `database/`.

`README.md` is the stock Laravel readme — ignore it.

## Commands

```bash
php artisan serve                                # plain dev server
php artisan octane:start --server=roadrunner     # production-shaped server (OCTANE_SERVER=roadrunner in .env)
docker compose up -d                             # full Sail stack: app (RoadRunner), queue worker, mysql, redis, phpmyadmin

php artisan migrate:fresh --seed                 # rebuild schema + run the full seeder chain
php artisan queue:work redis                     # needed for GenerateMasterPayrollArchiveJob outside Docker

php artisan test                                 # all tests
php artisan test --exclude-group=future          # what CI runs
php artisan test tests/Unit/Services/LibraryFileServiceTest.php        # single file
php artisan test --filter=test_user_can_login_with_valid_credentials  # single test

./vendor/bin/pint                                # formatter (no pint.json — Laravel preset)
```

**Test database.** `phpunit.xml` sets `DB_DATABASE=testing` but no `DB_CONNECTION`, so local runs hit **MySQL** (the `.env` connection) against a `testing` schema — that schema must exist. CI (`.github/workflows/run-tests.yml`) exports `DB_CONNECTION=sqlite` and runs on PRs into `develop`/`main`, excluding `@group future` — tests for unimplemented features are tagged that way (see `tests/Unit/PaymentCalculationTest.php`) so they don't block merges. **Consequence: never write MySQL-only SQL; it has to run on SQLite too.**

`.env` is configured for the Docker stack (`DB_HOST=mysql`, `DB_USERNAME=sail`, `CACHE_DRIVER=redis`, `QUEUE_CONNECTION=redis`). Running `artisan` on the host requires overriding `DB_HOST`.

Branching: work happens on `develop`; feature branches merge into it via PR.

## Architecture

### Controller → FormRequest → Interface → Service → Resource

Controllers (`app/Http/Controllers/Api/`) never touch Eloquent. They constructor-inject an interface from `app/Interfaces/`, and **`AppServiceProvider::register()` binds every interface to its concrete class — a new service that isn't registered there will fail to resolve.** Validation lives in `app/Http/Requests/`, response shaping in `app/Http/Resources/`, domain vocabulary in `app/Enums/`.

Two interface/service naming conventions coexist by team member — follow whichever the surrounding folder uses:

- **Admin style** — one interface per domain with several methods: `AdminInterfaces/LibraryFileServiceInterface` → `Services/LibraryFileService`. Uses Eloquent, returns models/paginators, and the controller trims via a Resource.
- **Secretary style** — one interface per use case with a single `Execute()`: `SecretaryInterfaces/Student_Management/ISecretaryGetAllStudents` → `Services/SecretaryServices/...`. Uses the `DB` query builder, returns hand-built arrays, no Resource.

### Decorator pipeline — `Logged(Cached(Base))`

Most Admin services are bound in `AppServiceProvider` to a hand-assembled chain of decorators from `app/Decorators/<ServiceName>/`, each implementing the same interface and wrapping the next: Course, LibraryFile, PlacementTest, Profile, Institute, WorkingHours, RemovedUser, Finance. **Add caching or logging by adding a decorator layer, never by editing the base service.**

Not decorated (bound straight to the concrete class): `AuthService`, `EmployeeService`, `HomePageService`, `LanguageService`, `StudentService`, `PayrollService`, `PayrollApprovalService`, `FileStorageService`, and the Secretary services.

**Cache invalidation follows two documented shapes** (all TTL 3600, all keys flat strings — Redis tags are not used):

- *Single-object services* — key on the entity id, `Cache::forget()` on write: `institute_info_{branchId}`, `working_hours_{branchId}`, `profile_{userId}`.
- *Paginated lists* — a version counter in the key, `Cache::increment()` on write to orphan every cached page at once: `invoices_v{n}_page_{p}_{perPage}`, `placement_tests_v{n}_...`, `removed_users_v{n}_...`. Read-only lists skip the counter (`library_files_page_{p}_{perPage}`).

The page number inside cached decorators comes from `request()->integer('page', 1)`, not a parameter.

### Branch scoping is implicit — and has two shapes

`app/Traits/BelongsToBranch.php` adds a global Eloquent scope filtering by the authenticated user's `employee.branch_id`. It's on 17 models (`Student`, `Teacher`, `Course`, `Employee`, `LibraryFile`, `PlacementTest`, `TeacherPayroll`, `EmployeePayroll`, treasury, reports, …). Consequences:

- Queries on those models silently return only the current employee's branch. `withoutGlobalScopes()` bypasses it (the trait does this itself when loading the employee profile).
- **The trait is read-side only.** It registers a global scope and nothing else — there is no `creating` hook, so it never populates `branch_id` on insert. Services set that column explicitly, and a `create()` that omits it fails on the NOT NULL constraint no matter who is authenticated. (Two long-standing test failures came from assuming otherwise.)
- **`users` has no `branch_id`**, so anything keyed off `User` — notably `RemovedUserService` — is institute-wide by necessity.
- Secretary services using `DB::table(...)` bypass the scope entirely.
- Seeders and tests with no authenticated user see everything.

Where a service needs the branch **explicitly** (Institute, WorkingHours), the controller derives it and handles absence itself — see `InstituteController::branchId()`, which returns `$request->user()->employee?->branch_id` and answers 403 `"Your account is not linked to a branch."` when null. Reuse that pattern rather than inventing another.

### Payroll

`TeacherPayroll` / `EmployeePayroll` carry a plain-string `status` of `draft` → `pending_approval` → `approved` — **there is no enum class for those**, string literals are used throughout. That is only true of the per-person payslip. The *period* — `payroll_periods.approval_status` — is backed by `App\Enums\PayrollApprovalStatus`, an eight-case enum whose happy path is `draft → pending_approval → payroll_approved → funds_requested → funds_sent_notification → funds_received → paid`, with `REJECTED` reachable from `pending_approval` only. **The case names are `PAYROLL_APPROVED` and `FUNDS_SENT_NOTIFICATION`, not `APPROVED` / `FUNDS_SENT`** — the shorter names do not exist and guessing them is a fatal error. The two vocabularies overlap by name and mean different things: one is a payslip, the other is a month. An off-ladder transition on the period answers **409** (`AccountantApiException::conflict()`), not 422. `PayrollService` enforces a visibility lock (`status != 'draft'`) so admins never see drafts, and computes totals from a `clone`d query before paginating at 10/page.

`PayrollApprovalService::approveMonth()` bulk-flips `pending_approval` → `approved` for both tables inside one `DB::transaction`, then dispatches `GenerateMasterPayrollArchiveJob` to Redis (180s timeout) — but **the job's PDF generation is entirely commented out** because `barryvdh/laravel-dompdf` is not in `composer.json`. `app/Http/Resources/views/PDFs/master_payroll_ledger.blade.php` is the waiting template. Installing dompdf and uncommenting is the remaining work.

Month arguments use the string format `M-Y` (e.g. `Aug-2026`), parsed with `Carbon::createFromFormat`.

### Routes

`routes/api.php` holds only the public routes, the JMeter dump and the disabled payroll block. Each role's routes live in its own file — `routes/admin.php`, `routes/accountant.php`, `routes/student.php`, `routes/secretary.php` — and all five are loaded by `RouteServiceProvider` under the same `api` middleware and the same `/api` prefix, **with no prefix of their own**, so every URL is unchanged from when they shared one file. Admin URLs in particular stay flat (`/api/getPayroll`, not `/api/admin/getPayroll`) because the Postman contract writes them that way. A new route goes in its role's file; a role file is also the natural place to hang role middleware when the permissions phase arrives.

### Auth

Sanctum tokens, no session/SPA middleware (`EnsureFrontendRequestsAreStateful` is commented out in `app/Http/Kernel.php`). `AuthService::login()` requires `device_name` + `device_uuid`: `personal_access_tokens` has an added `device_id` column (migration `2026_07_20_185952`), prior tokens for the same device are deleted, and a `NewDeviceLoginAlert` mail notification is sent. Inactive users (`is_active = false`) are rejected. `User` uses `SoftDeletes` — the RemovedUser feature is `onlyTrashed()` + `restore()`.

**Authorization is ad-hoc.** `roles`, `permissions`, `role_user`, `permission_role` tables and models exist (seeded by `AuthorizationSeeder`), but there is no policy or middleware layer. The only role check in the codebase is inline: `$user->roles()->where('name', 'admin')->exists()` in `StudentController::blacklist`. The Admin design docs state authorization is deliberately `auth:sanctum`-only for now.

Not every route is authenticated. The three payroll routes (`/payrolls`, `/payrolls/approve`, `/finance/payrolls/archive/{year}/{month}`) are commented out entirely in `routes/api.php` — they sat outside the `auth:sanctum` group despite being indented as though inside it — and every route in `routes/secretary.php` has its `->middleware('auth:sanctum')` commented out.

### Response shape

Endpoints return `{ status, message, data }` assembled in the controller. **Pagination placement is deliberately inconsistent** because each endpoint mirrors its Postman contract example verbatim — `getAllLanguagesFiles` puts `pagination` as a root-level sibling of `data`, while `getAllPlacementTestFiles` nests it inside `data` alongside `items`. Some contracts also pin unusual status codes (`editTestFile` returns **201**, not 200) and reproduce typos in message strings. When touching these, match the contract, not the convention.

### Stubbed data

`FinanceService` reads nothing from the database — every value is hardcoded from the Postman contract, each marked `TO-DO: until we make the table for (matter)`, because the Accountant ERD doesn't exist yet. `getSalaries` accepts and deliberately ignores its `$filters`.

### File uploads

`FileStorageService` (bound to `FileStorageServiceInterface`, intentionally undecorated) stores under the `public` disk with a UUID filename and returns a **public URL**. `delete()` reverses that by stripping `/storage/` back to a relative path. Rows store URLs, not paths — keep that in mind when writing new upload code.

### Rate limiting

`RouteServiceProvider` defines the `api` limiter as 60/min keyed by user id or IP, with an IP whitelist from `RATE_LIMIT_WHITELIST` (exposed as `config('app.rate_limit_whitelist')`) returning `Limit::none()` — used so JMeter load tests and CI aren't throttled. `POST /api/test-jmeter` exists purely to dump incoming request data into `storage/logs/laravel.log`.

## Design docs

`docs/superpowers/specs/` and `docs/superpowers/plans/` hold the approved design and task-by-task plan for the Admin Library / Finance / Settings work — they document the decorator template, cache-key table, and per-endpoint contract decisions, and are the best reference before extending those domains. Both state that API contracts come from the Postman workspace **Project 2 (react)**, collection **`1-Admin`**, where the `*-CONTRACT-Success` example is authoritative — including where it contradicts the saved request URL. No Postman collection is checked into the repo.

## Gotchas

- **`User` has no `name` column or accessor** (only `first_name` / `middle_name` / `last_name`), yet `PayrollService` and the payroll blade read `$payroll->teacher->user->name` — those fields come back **null**. Build the full name explicitly.
- **Octane statefulness**: the app runs under RoadRunner, so avoid static/request state that leaks between requests in services and decorators. `.rr.yaml` is present but **empty (0 bytes)** — RoadRunner gets its config from Octane defaults, not that file.
- **The ERD is NOT `erd.xml`.** The live diagram is `/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current/Management - komy- v2 - Copy.drawio` (82 tables), and that is the file every schema change updates. `erd.xml` in the repo is a stale 2024 export with 37 tables under the original design's spellings (`Announcments`, `Gorvenorate`, `Employees_Bonuses`) — it has never tracked the schema and reading it will give you a badly wrong picture of the database. Confirm the table count with `grep -o 'style="[^"]*shape=table[^"]*"' <file> | grep -c 'childLayout=tableLayout'`; a bare `shape=table` grep also matches `tableRow` children and reports roughly double.
- `erd.xml`, `parsed_erd.txt`, `app/Models/Models.zip` are design/backup artifacts, and `ZipForAI.bat` just zips `app config routes database` to the Desktop for pasting into a chatbot — none are part of the build.
