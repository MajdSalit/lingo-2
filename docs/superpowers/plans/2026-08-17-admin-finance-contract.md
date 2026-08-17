# Admin "Finanace" Contract Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship the 27 endpoints of the Admin `Finanace` Postman collection, split `routes/api.php` into per-role route files without changing a single URL, and leave the codebase ready for the permissions phase.

**Architecture:** Six folder-shaped services under `App\Services\Admin`, each behind an interface bound in `AppServiceProvider::register()`, reached by six thin controllers that never touch Eloquent. Six endpoints delegate to already-shipped Accountant services rather than reimplementing them. Two schema changes: a new `language_session_durations` table and four columns on `employee_ledgers`.

**Tech Stack:** Laravel 10, PHP 8.2, Sanctum, Eloquent, Redis cache, PHPUnit. Runs under Octane/RoadRunner in Docker.

## Global Constraints

- **The design spec is `docs/superpowers/specs/2026-08-17-admin-finance-contract-design.md`.** Every section reference below (§3, §5.2, …) points into it. Read the referenced section before starting a task.
- **No PHP on the host.** Every command runs through Docker: `docker compose exec -T laravel.test <cmd>`.
- **Octane holds compiled code in memory.** After editing PHP: restart `laravel.test` FIRST, then `php artisan cache:clear`. In that order.
- **Never touch Secretary code.** Files under any path containing "secretary", and the Secretary lines in the route files, are a teammate's. Task 2 moves them verbatim and is the only task allowed near them. Never run `./vendor/bin/pint` on a Secretary path.
- **Every query must run on SQLite as well as MySQL.** CI exports `DB_CONNECTION=sqlite`. No MySQL-only SQL — no `JSON_EXTRACT`, no `GROUP_CONCAT` options, no `INTERVAL` arithmetic.
- **`BelongsToBranch` is read-side only.** It has no `creating` hook and never populates `branch_id` on insert. Every `create()` in this plan sets `branch_id` explicitly.
- **`User` has no `name` column.** Only `first_name`, `middle_name`, `last_name`. Build full names explicitly; `$user->name` returns null.
- **All URLs stay flat and unprefixed**, exactly as the Postman collection writes them: `/api/getPayroll`, not `/api/admin/getPayroll`.
- **Response envelope is `{ status, message, data }`** assembled in the controller. Messages are copied **verbatim** from the collection, typos included.
- **Currency:** payroll, ledgers and reports are SYP-new only. The cashbox keeps its USD fields. Bonuses answer `"currency": "SYP"` even though the contract example says USD (spec §1 decision 8).
- **Money writes go inside `DB::transaction()`.** Note that under `RefreshDatabase` a transaction guard is inert (the test already holds one), but `afterCommit` does fire.
- **Cache rules:** TTL 3600, flat string keys, no tags, every key carries its branch. Page number from `request()->integer('page', 1)`. Version counters use `Cache::add($k, 1, 3600)` **before** `Cache::increment($k)`, inside `DB::afterCommit()`.
- **Commit after every task.** Message format: `feat(admin): <what> (Finanace, task N)`.

---

## File Structure

**Created:**

```
database/migrations/2026_08_17_500001_create_language_session_durations_table.php
database/migrations/2026_08_17_500002_add_bonus_columns_to_employee_ledgers.php
app/Models/LanguageSessionDuration.php

routes/admin.php                 existing flat Admin routes + the 27 new ones
routes/accountant.php            the accountant/ prefix group, moved
routes/student.php               the v1/ prefix group, moved
routes/secretary.php             the Secretary block, moved VERBATIM

app/Interfaces/Admin/{AdminPayroll,Cashbox,Reports,Schedule,AdminReceipt,Bonus}ServiceInterface.php
app/Services/Admin/{AdminPayroll,Cashbox,Reports,Schedule,AdminReceipt,Bonus}Service.php
app/Http/Controllers/Api/Admin/{AdminPayroll,Cashbox,Reports,Schedule,AdminReceipt,Bonus}Controller.php
app/Http/Requests/Admin/  (11 request classes, listed per task)
app/Http/Resources/Admin/ (9 resource classes, listed per task)
app/Decorators/Admin/{ReportsService,ScheduleService,...}/  (Logged for six, Cached for three)

tests/Feature/Admin/{Bonus,AdminPayroll,Cashbox,Reports,Announcement,Complaint,Schedule,AdminReceipt}EndpointsTest.php
tests/Feature/Admin/AdminRouteCoverageTest.php
tests/Feature/Admin/RouteSplitParityTest.php
```

**Modified:**

```
routes/api.php                             reduced to public routes + JMeter + disabled payroll block
app/Providers/RouteServiceProvider.php     loads five route files instead of one
app/Providers/AppServiceProvider.php       six new bindings, decorated in Task 10
app/Models/EmployeeLedger.php              new fillables, casts, SoftDeletes, branch/creator relations
app/Models/Language.php                    sessionDuration() relation
tests/Feature/Accountant/AccountantRouteCoverageTest.php   Secretary guards follow the move
erd.xml                                    two schema changes drawn
```

**Boundaries.** `ReportsService` carries reports + complaints + announcements because the Postman folder does (spec §4.1). It is the one file at risk of sprawl; Tasks 6 and 7 split its construction so neither task reviews more than five methods at once.

---

### Task 1: Schema — session durations and bonus columns

**Files:**
- Create: `database/migrations/2026_08_17_500001_create_language_session_durations_table.php`
- Create: `database/migrations/2026_08_17_500002_add_bonus_columns_to_employee_ledgers.php`
- Create: `app/Models/LanguageSessionDuration.php`
- Modify: `app/Models/EmployeeLedger.php`
- Modify: `app/Models/Language.php`
- Test: `tests/Feature/Admin/AdminSchemaTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: table `language_session_durations` (`id`, `language_id` unique FK, `duration_minutes` unsignedSmallInteger, timestamps); `employee_ledgers` gains `branch_id` (nullable FK branches), `bonus_date` (nullable date), `created_by` (nullable FK employees), `deleted_at`. Model `App\Models\LanguageSessionDuration` with `$fillable = ['language_id','duration_minutes']`. `Language::sessionDuration(): HasOne`. `EmployeeLedger` uses `SoftDeletes` and exposes `branch()`, `creator()`.

Read spec §2 before starting.

- [ ] **Step 1: Write the failing schema test**

Create `tests/Feature/Admin/AdminSchemaTest.php`:

```php
<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\EmployeeLedger;
use App\Models\Language;
use App\Models\LanguageSessionDuration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pins the two schema changes of spec §2. These assertions are what stop a later
 * migration from quietly dropping a column the payroll or bonus code depends on.
 */
class AdminSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_language_session_durations_table_has_its_columns(): void
    {
        $this->assertTrue(Schema::hasTable('language_session_durations'));
        $this->assertTrue(Schema::hasColumns('language_session_durations', [
            'id', 'language_id', 'duration_minutes', 'created_at', 'updated_at',
        ]));
    }

    public function test_a_language_has_at_most_one_duration(): void
    {
        $language = Language::create(['name' => 'Klingon']);
        LanguageSessionDuration::create(['language_id' => $language->id, 'duration_minutes' => 90]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        LanguageSessionDuration::create(['language_id' => $language->id, 'duration_minutes' => 45]);
    }

    public function test_language_exposes_its_duration(): void
    {
        $language = Language::create(['name' => 'Sindarin']);
        LanguageSessionDuration::create(['language_id' => $language->id, 'duration_minutes' => 45]);

        $this->assertSame(45, $language->fresh()->sessionDuration->duration_minutes);
    }

    public function test_employee_ledgers_gained_the_bonus_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('employee_ledgers', [
            'branch_id', 'bonus_date', 'created_by', 'deleted_at',
        ]));
    }

    /**
     * The columns must be NULLABLE. Existing ledger rows have no branch and no grant
     * date, and a NOT NULL column would make the migration unrunnable against real data.
     */
    public function test_a_ledger_row_can_be_written_without_the_new_columns(): void
    {
        $ledger = EmployeeLedger::create([
            'employee_id' => 1,
            'amount' => 5000,
            'description' => 'auto-earned, no branch',
        ]);

        $this->assertNull($ledger->branch_id);
        $this->assertNull($ledger->bonus_date);
        $this->assertNull($ledger->created_by);
    }

    public function test_employee_ledgers_soft_delete(): void
    {
        $ledger = EmployeeLedger::create([
            'employee_id' => 1, 'amount' => 100, 'description' => 'x',
        ]);
        $ledger->delete();

        $this->assertSoftDeleted('employee_ledgers', ['id' => $ledger->id]);
    }
}
```

Note: `test_a_ledger_row_can_be_written_without_the_new_columns` and `test_employee_ledgers_soft_delete` need an employee with id 1 to satisfy the FK. Add a `setUp()` that creates a governorate → area → branch → user → employee chain, following the fixture shape in `tests/Feature/Accountant/CourseEndpointsTest.php`. If `employee_id` has no FK constraint on SQLite, the chain is still required for MySQL.

- [ ] **Step 2: Run the test to verify it fails**

```bash
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/AdminSchemaTest.php
```

Expected: FAIL — `Class "App\Models\LanguageSessionDuration" not found` and `Failed asserting that false is true` for the table.

- [ ] **Step 3: Write the session-durations migration**

`database/migrations/2026_08_17_500001_create_language_session_durations_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session length is fixed per language (spec §2.1). This is the only source of a
 * session's duration in the project — `courses.duration` is the course's length in
 * months, not a session length.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('language_session_durations', function (Blueprint $table) {
            $table->id();
            // Unique: one duration per language, enforced by the database rather than
            // by a service check a concurrent request could race.
            $table->foreignId('language_id')->unique()->constrained('languages')->restrictOnDelete();
            $table->unsignedSmallInteger('duration_minutes');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('language_session_durations');
    }
};
```

- [ ] **Step 4: Write the employee_ledgers migration**

`database/migrations/2026_08_17_500002_add_bonus_columns_to_employee_ledgers.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bonuses are commissions (spec §1 decision 6), so they live in `employee_ledgers`
 * alongside the rows `StudentFinanceService::creditCollectionCommission()` writes.
 * The four columns are what hand-granted bonuses need and auto-earned rows do not:
 * a grant date distinct from created_at, an author, a branch, and recoverable deletes.
 *
 * Every column is NULLABLE. Existing rows have none of these values and the migration
 * must not fail on a row it cannot resolve.
 *
 * DELIBERATELY no `currency` column: ledgers are SYP-new only (spec §1 decision 8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_ledgers', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('employee_id')
                ->constrained('branches')->nullOnDelete();
            $table->date('bonus_date')->nullable()->after('amount');
            $table->foreignId('created_by')->nullable()->after('description')
                ->constrained('employees')->nullOnDelete();
            $table->softDeletes();
        });

        // Backfill what is resolvable. Both stay nullable, so a row whose employee has
        // been hard-deleted simply keeps a null branch rather than blocking the migration.
        DB::table('employee_ledgers')->whereNull('branch_id')->update([
            'branch_id' => DB::raw('(select branch_id from employees where employees.id = employee_ledgers.employee_id)'),
        ]);
        DB::table('employee_ledgers')->whereNull('bonus_date')->update([
            'bonus_date' => DB::raw('date(created_at)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('employee_ledgers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['bonus_date', 'deleted_at']);
        });
    }
};
```

`date(created_at)` and the correlated subquery both work on MySQL and SQLite. Verify on both before committing (Step 7).

- [ ] **Step 5: Write the model**

`app/Models/LanguageSessionDuration.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LanguageSessionDuration extends Model
{
    use HasFactory;

    protected $fillable = ['language_id', 'duration_minutes'];

    protected $casts = ['duration_minutes' => 'integer'];

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }
}
```

Add to `app/Models/Language.php`:

```php
public function sessionDuration(): \Illuminate\Database\Eloquent\Relations\HasOne
{
    return $this->hasOne(LanguageSessionDuration::class);
}
```

Modify `app/Models/EmployeeLedger.php` — add `SoftDeletes` to the `use` line inside the class, extend `$fillable` with `'branch_id', 'bonus_date', 'created_by'`, cast `'bonus_date' => 'date'`, and add:

```php
public function branch(): BelongsTo
{
    return $this->belongsTo(Branch::class);
}

public function creator(): BelongsTo
{
    return $this->belongsTo(Employee::class, 'created_by');
}
```

- [ ] **Step 6: Run the test to verify it passes**

```bash
docker compose exec -T laravel.test php artisan migrate
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/AdminSchemaTest.php
```

Expected: PASS, 6 tests.

- [ ] **Step 7: Verify on SQLite too**

```bash
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/AdminSchemaTest.php
```

Expected: PASS. If the backfill subquery fails here, rewrite it as a chunked PHP loop rather than raw SQL — correctness on both engines outweighs one-statement elegance.

- [ ] **Step 8: Update the ERD**

Open `erd.xml` and add the `language_session_durations` table (3 columns + timestamps, FK to `languages`) and the four new `employee_ledgers` columns, following the drawing conventions of the tables added in Phases 2–4. Table count goes 81 → 82.

Verify the count with a precise grep — a loose `shape=table` match also catches `tableRow` children and will report a wrong number:

```bash
grep -o 'style="[^"]*shape=table[^"]*"' erd.xml | grep -c 'childLayout=tableLayout'
```

- [ ] **Step 9: Commit**

```bash
git add database/migrations app/Models tests/Feature/Admin/AdminSchemaTest.php erd.xml
git commit -m "feat(admin): session durations per language and bonus columns on the ledger (Finanace, task 1)"
```

---

### Task 2: Split the routes into per-role files

**Files:**
- Create: `routes/admin.php`, `routes/accountant.php`, `routes/student.php`, `routes/secretary.php`
- Modify: `routes/api.php`, `app/Providers/RouteServiceProvider.php:44-47`
- Modify: `tests/Feature/Accountant/AccountantRouteCoverageTest.php:356-405`
- Test: `tests/Feature/Admin/RouteSplitParityTest.php`

**Interfaces:**
- Consumes: nothing from Task 1.
- Produces: four new route files, each opening its own `Route::middleware('auth:sanctum')->group(...)` with **no prefix**. Later tasks add their routes to `routes/admin.php` only.

Read spec §4.3 and §4.4 before starting. **This is the one task permitted near Secretary code, and only to move it verbatim.**

- [ ] **Step 1: Capture the current route table as the baseline**

```bash
docker compose exec -T laravel.test php artisan route:list --json > /tmp/routes-before.json
docker compose exec -T laravel.test php artisan route:list --json | php -r 'foreach (json_decode(stream_get_contents(STDIN), true) as $r) { echo $r["method"]." ".$r["uri"]."\n"; }' | sort > /tmp/routes-before.txt
wc -l /tmp/routes-before.txt
```

Keep `/tmp/routes-before.txt`. It is the acceptance criterion for this whole task.

- [ ] **Step 2: Write the failing parity test**

Create `tests/Feature/Admin/RouteSplitParityTest.php`:

```php
<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The route split of spec §4.3 must change no URL. This asserts the properties that
 * would break if a group gained a prefix or a file were forgotten in
 * RouteServiceProvider — which is the failure mode a split invites.
 */
class RouteSplitParityTest extends TestCase
{
    public function test_every_role_route_file_is_loaded(): void
    {
        foreach (['admin', 'accountant', 'student', 'secretary'] as $file) {
            $this->assertFileExists(base_path("routes/{$file}.php"));
        }

        $uris = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->all();

        // One landmark URL from each file. If a file is not loaded, its landmark is gone.
        $this->assertContains('api/getAllLanguages', $uris);              // admin.php
        $this->assertContains('api/accountant/system/bootstrap', $uris);  // accountant.php
        $this->assertContains('api/v1/getHomePage', $uris);               // student.php
        $this->assertContains('api/getAllStudents', $uris);               // secretary.php
    }

    public function test_no_route_gained_an_admin_prefix(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->all();

        foreach ($uris as $uri) {
            $this->assertStringStartsNotWith('api/admin/', $uri,
                "the split must not prefix Admin routes — {$uri} did");
        }
    }

    public function test_the_admin_routes_are_still_behind_sanctum(): void
    {
        $route = collect(Route::getRoutes())
            ->first(fn ($r) => $r->uri() === 'api/getAllLanguages');

        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
    }
}
```

- [ ] **Step 3: Run it to verify it fails**

```bash
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/RouteSplitParityTest.php
```

Expected: FAIL — `routes/admin.php` does not exist.

- [ ] **Step 4: Create the four route files**

Move blocks out of `routes/api.php` **by cut-and-paste, changing no line of route logic**:

- `routes/admin.php` ← the flat Admin routes currently at `routes/api.php:48-106`
- `routes/accountant.php` ← the `Route::prefix('accountant')` group at `routes/api.php:164-383`
- `routes/student.php` ← the `Route::prefix('v1')` group at `routes/api.php:116-157`
- `routes/secretary.php` ← everything from the `Secretary API's by Komei.A.Fakeher` comment banner to end of file, **verbatim, including the commented-out `->middleware('auth:sanctum')` fragments and the banner itself**

Each of the first three opens with its own guard. `routes/admin.php`:

```php
<?php

use App\Http\Controllers\Api\Admin\CourseController;
// ... one use statement per controller referenced below

/*
|--------------------------------------------------------------------------
| Admin routes
|--------------------------------------------------------------------------
| Split out of routes/api.php on 2026-08-17 (spec §4.3). NO PREFIX — every
| URL here is flat and unchanged, because the Postman contract writes them
| flat. Registered under the `api` middleware and the /api prefix by
| RouteServiceProvider, exactly as api.php is.
*/

Route::middleware('auth:sanctum')->group(function () {
    // ... the moved routes, unchanged
});
```

`routes/secretary.php` gets the same `<?php` opener and its `use App\Http\Controllers\Api\SecretaryController;`, then the banner and the routes verbatim. **Do not add a `Route::middleware` wrapper to the Secretary file** — those routes have their auth commented out and that is their owner's decision, not yours.

`routes/api.php` keeps only: the `use` statements it still needs, the public `/login` and `/register`, the disabled-payroll comment block, and the `/test-jmeter` route.

- [ ] **Step 5: Load them from RouteServiceProvider**

Replace `app/Providers/RouteServiceProvider.php:45-47` with:

```php
Route::middleware('api')
    ->prefix('api')
    ->group(base_path('routes/api.php'));

// Split by role on 2026-08-17 (spec §4.3). Same middleware and same prefix as
// api.php above, so no URL changes — each file just owns one role's routes and
// becomes the natural place to hang role middleware in the permissions phase.
foreach (['admin', 'accountant', 'student', 'secretary'] as $role) {
    Route::middleware('api')
        ->prefix('api')
        ->group(base_path("routes/{$role}.php"));
}
```

- [ ] **Step 6: Verify the route table is byte-identical**

```bash
docker compose exec -T laravel.test php artisan optimize:clear
docker compose exec -T laravel.test php artisan route:list --json | php -r 'foreach (json_decode(stream_get_contents(STDIN), true) as $r) { echo $r["method"]." ".$r["uri"]."\n"; }' | sort > /tmp/routes-after.txt
diff /tmp/routes-before.txt /tmp/routes-after.txt && echo "IDENTICAL"
```

Expected: `IDENTICAL`. **If diff prints anything, stop and fix it before continuing** — a changed URL is a broken frontend, and this is the only moment it is cheap to catch.

- [ ] **Step 7: Update the two Secretary guards to follow the move**

In `tests/Feature/Accountant/AccountantRouteCoverageTest.php`, the guards currently assume Secretary lives in `routes/api.php` and that no secretary-pathed file may appear in a diff. Both assertions are preserved; only their location changes.

Replace `test_secretary_code_is_byte_identical_to_its_baseline` so it compares **content** rather than treating a rename as a violation:

```php
/**
 * Secretary belongs to a teammate. Not one byte of its LOGIC may change.
 *
 * On 2026-08-17 the Secretary routes moved from routes/api.php to routes/secretary.php
 * (spec §4.4). A rename shows up in `git diff --name-only` as a change, so this compares
 * file CONTENTS against the baseline instead of merely noticing that a path appeared.
 * The assertion is unchanged: every Secretary file still matches the baseline exactly.
 */
public function test_secretary_code_is_byte_identical_to_its_baseline(): void
{
    $this->skipUnlessBaselineIsAvailable();

    $baselineFiles = array_filter(
        explode("\n", $this->git('ls-tree -r --name-only '.self::SECRETARY_BASELINE)),
        fn ($path) => stripos($path, 'secretary') !== false
    );

    foreach ($baselineFiles as $path) {
        $atBaseline = $this->git('show '.self::SECRETARY_BASELINE.':'.$path);
        $onHead = file_exists(base_path($path)) ? (string) file_get_contents(base_path($path)) : null;

        $this->assertNotNull($onHead, "Secretary file {$path} has been deleted");
        $this->assertSame($atBaseline, rtrim($onHead, "\n"),
            "Secretary file {$path} differs from ".self::SECRETARY_BASELINE);
    }
}
```

Replace `test_the_secretary_lines_of_the_route_file_are_unchanged` so it reads from the new home:

```php
/**
 * The Secretary route lines, compared across the 2026-08-17 move from api.php to
 * secretary.php. Same lines, same order, new file.
 */
public function test_the_secretary_lines_of_the_route_file_are_unchanged(): void
{
    $this->skipUnlessBaselineIsAvailable();

    $atBaseline = $this->secretaryLines(
        $this->git('show '.self::SECRETARY_BASELINE.':routes/api.php')
    );
    $onHead = $this->secretaryLines((string) file_get_contents(base_path('routes/secretary.php')));

    $this->assertSame($atBaseline, $onHead,
        'the Secretary route lines have changed since the baseline');
}
```

- [ ] **Step 8: Mutation-test the guards**

A guard that cannot fail is worse than no guard. Prove both still bite:

```bash
echo "" >> app/Http/Controllers/Api/SecretaryController.php
docker compose exec -T laravel.test php artisan test tests/Feature/Accountant/AccountantRouteCoverageTest.php --filter=secretary
```

Expected: **FAIL**. Then revert and confirm it passes:

```bash
git checkout app/Http/Controllers/Api/SecretaryController.php
docker compose exec -T laravel.test php artisan test tests/Feature/Accountant/AccountantRouteCoverageTest.php --filter=secretary
```

Expected: PASS. Do the same for a stray line in `routes/secretary.php`.

- [ ] **Step 9: Run the whole suite**

```bash
docker compose exec -T laravel.test php artisan test
```

Expected: same pass/fail counts as before the split. Two failures from the owner's uncommitted `middle_name` change are pre-existing and not caused by this task — confirm they are the same two.

- [ ] **Step 10: Commit**

```bash
git add routes app/Providers/RouteServiceProvider.php tests/Feature/Admin/RouteSplitParityTest.php tests/Feature/Accountant/AccountantRouteCoverageTest.php
git commit -m "refactor(routes): split api.php into per-role files, no URL changes (Finanace, task 2)"
```

---

### Task 3: Bonuses — 4 endpoints

**Files:**
- Create: `app/Interfaces/Admin/BonusServiceInterface.php`, `app/Services/Admin/BonusService.php`
- Create: `app/Http/Controllers/Api/Admin/BonusController.php`
- Create: `app/Http/Requests/Admin/StoreBonusRequest.php`, `app/Http/Requests/Admin/UpdateBonusRequest.php`
- Create: `app/Http/Resources/Admin/BonusResource.php`
- Modify: `routes/admin.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/BonusEndpointsTest.php`

**Interfaces:**
- Consumes: `employee_ledgers.branch_id`, `bonus_date`, `created_by`, `deleted_at` from Task 1; `routes/admin.php` from Task 2.
- Produces: `BonusServiceInterface` with
  `index(int $branchId, int $perPage = 10): LengthAwarePaginator`,
  `store(int $branchId, int $employeeId, array $data): EmployeeLedger`,
  `update(int $branchId, int $id, array $data): EmployeeLedger`,
  `destroy(int $branchId, int $id): void`.

Read spec §5.6 before starting. Bonuses go first because they are the smallest complete domain and shake out the controller/interface/binding/route path that the other five tasks repeat.

**The rule that matters:** a ledger row carrying a `source_type` was earned automatically from a `commission_rule`. `update()` and `destroy()` must refuse it (spec §1 decision 7). `index()` returns both kinds so the totals match payroll.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Admin/BonusEndpointsTest.php`. Build the fixture in `setUp()`: governorate → area → branch → user → employee (following `tests/Feature/Accountant/CourseEndpointsTest.php`), plus a second branch. Then:

```php
public function test_index_lists_both_hand_granted_and_auto_earned_rows(): void
{
    EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 100, 'description' => 'Performance',
        'bonus_date' => '2026-05-05', 'created_by' => $this->employee->id,
    ]);
    EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 50, 'description' => 'Fine collection commission',
        'source_type' => 'student_fines', 'source_id' => 7,
    ]);

    Sanctum::actingAs($this->user);
    $response = $this->getJson('/api/getBonuses');

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('message', 'Bonuses retrieved successfully.')
        ->assertJsonCount(2, 'data.items');
}

/** Currency is SYP, overriding the contract's USD (spec §1 decision 8). */
public function test_currency_is_always_syp(): void
{
    EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
    ]);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getBonuses')->assertJsonPath('data.items.0.currency', 'SYP');
}

/** The full name is built explicitly — User has no `name` column. */
public function test_employee_name_is_built_from_the_name_parts(): void
{
    EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
    ]);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getBonuses')
        ->assertJsonPath('data.items.0.employeeName', 'Ahmad Ali');   // first_name last_name of the fixture
}

public function test_another_branchs_bonuses_are_not_listed(): void
{
    EmployeeLedger::create([
        'employee_id' => $this->otherEmployee->id, 'branch_id' => $this->otherBranch->id,
        'amount' => 999, 'description' => 'Other branch', 'bonus_date' => '2026-05-05',
    ]);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getBonuses')->assertJsonCount(0, 'data.items');
}

public function test_store_writes_a_hand_granted_row(): void
{
    Sanctum::actingAs($this->user);

    $response = $this->postJson('/api/addBonus', [
        'role' => 'Teacher',
        'employeeId' => $this->employee->id,
        'amount' => 100,
        'currency' => 'SYP',
        'date' => '2026-05-05',
        'reason' => 'Performance',
    ]);

    $response->assertOk()->assertJsonPath('message', 'Bonus added successfully.');

    $this->assertDatabaseHas('employee_ledgers', [
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'amount' => 100,
        'description' => 'Performance',
        'bonus_date' => '2026-05-05',
        'created_by' => $this->employee->id,
        'source_type' => null,          // absence of a source is what marks it hand-granted
    ]);
}

public function test_update_changes_a_hand_granted_row(): void
{
    $bonus = EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
    ]);

    Sanctum::actingAs($this->user);

    $this->putJson("/api/editBonus/{$bonus->id}", [
        'role' => 'Teacher', 'employeeId' => $this->employee->id,
        'amount' => 120, 'currency' => 'SYP',
        'date' => '2026-05-05', 'reason' => 'Performance and punctuality',
    ])->assertOk()->assertJsonPath('message', 'Bonus updated successfully.');

    $this->assertDatabaseHas('employee_ledgers', [
        'id' => $bonus->id, 'amount' => 120,
        'description' => 'Performance and punctuality',
    ]);
}

/** THE guard of spec §1 decision 7. An auto-earned commission is not the admin's to rewrite. */
public function test_update_refuses_an_auto_earned_row(): void
{
    $earned = EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 50, 'description' => 'Fine collection commission',
        'source_type' => 'student_fines', 'source_id' => 7,
    ]);

    Sanctum::actingAs($this->user);

    $this->putJson("/api/editBonus/{$earned->id}", [
        'role' => 'Teacher', 'employeeId' => $this->employee->id,
        'amount' => 5000, 'currency' => 'SYP',
        'date' => '2026-05-05', 'reason' => 'nice try',
    ])->assertStatus(422);

    // Nothing written — assert the ORIGINAL value survives, not merely that it 422'd.
    $this->assertDatabaseHas('employee_ledgers', ['id' => $earned->id, 'amount' => 50]);
}

public function test_destroy_refuses_an_auto_earned_row(): void
{
    $earned = EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 50, 'description' => 'commission',
        'source_type' => 'student_fines', 'source_id' => 7,
    ]);

    Sanctum::actingAs($this->user);

    $this->deleteJson("/api/deleteBonus/{$earned->id}")->assertStatus(422);
    $this->assertNotSoftDeleted('employee_ledgers', ['id' => $earned->id]);
}

public function test_destroy_soft_deletes_a_hand_granted_row(): void
{
    $bonus = EmployeeLedger::create([
        'employee_id' => $this->employee->id, 'branch_id' => $this->branch->id,
        'amount' => 100, 'description' => 'Performance', 'bonus_date' => '2026-05-05',
    ]);

    Sanctum::actingAs($this->user);

    $this->deleteJson("/api/deleteBonus/{$bonus->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Bonus deleted successfully.')
        ->assertJsonPath('data.bonusId', $bonus->id);

    $this->assertSoftDeleted('employee_ledgers', ['id' => $bonus->id]);
}

public function test_editing_another_branchs_bonus_is_refused(): void
{
    $foreign = EmployeeLedger::create([
        'employee_id' => $this->otherEmployee->id, 'branch_id' => $this->otherBranch->id,
        'amount' => 999, 'description' => 'Other branch', 'bonus_date' => '2026-05-05',
    ]);

    Sanctum::actingAs($this->user);

    $this->putJson("/api/editBonus/{$foreign->id}", [
        'role' => 'Teacher', 'employeeId' => $this->otherEmployee->id,
        'amount' => 1, 'currency' => 'SYP', 'date' => '2026-05-05', 'reason' => 'x',
    ])->assertStatus(404);

    $this->assertDatabaseHas('employee_ledgers', ['id' => $foreign->id, 'amount' => 999]);
}
```

- [ ] **Step 2: Run to verify they fail**

```bash
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/BonusEndpointsTest.php
```

Expected: FAIL — 404 on every route.

- [ ] **Step 3: Write the interface**

`app/Interfaces/Admin/BonusServiceInterface.php`:

```php
<?php

namespace App\Interfaces\Admin;

use App\Models\EmployeeLedger;
use Illuminate\Pagination\LengthAwarePaginator;

interface BonusServiceInterface
{
    public function index(int $branchId, int $perPage = 10): LengthAwarePaginator;

    public function store(int $branchId, int $employeeId, array $data): EmployeeLedger;

    public function update(int $branchId, int $id, array $data): EmployeeLedger;

    public function destroy(int $branchId, int $id): void;
}
```

- [ ] **Step 4: Write the service**

`app/Services/Admin/BonusService.php`:

```php
<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\BonusServiceInterface;
use App\Models\EmployeeLedger;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * Bonuses are commissions (spec §1 decision 6): they are rows in `employee_ledgers`,
 * the same table `StudentFinanceService::creditCollectionCommission()` writes into.
 *
 * Two kinds of row live there and only one is the admin's to edit. A row carrying a
 * `source_type` was computed by a service from a `commission_rule`; rewriting it would
 * let an admin silently restate money the system derived, with no record of the original.
 * A row with no `source_type` was granted by hand here. `index()` returns both, so the
 * screen's totals match the payslip; `update()` and `destroy()` touch only the second.
 */
class BonusService implements BonusServiceInterface
{
    #[Override]
    public function index(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        return EmployeeLedger::with(['employee.user', 'creator'])
            ->where('branch_id', $branchId)
            ->orderByDesc('bonus_date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    #[Override]
    public function store(int $branchId, int $employeeId, array $data): EmployeeLedger
    {
        // branch_id set explicitly: BelongsToBranch is read-side only and never
        // populates it on insert.
        return EmployeeLedger::create([
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'amount' => $data['amount'],
            'bonus_date' => $data['date'],
            'description' => $data['reason'],
            'created_by' => $data['createdBy'],
            // No source_type. Its absence is what marks this hand-granted.
        ]);
    }

    #[Override]
    public function update(int $branchId, int $id, array $data): EmployeeLedger
    {
        $bonus = $this->ownRow($branchId, $id);
        $this->refuseAutoEarned($bonus);

        $bonus->update([
            'employee_id' => $data['employeeId'],
            'amount' => $data['amount'],
            'bonus_date' => $data['date'],
            'description' => $data['reason'],
        ]);

        return $bonus->fresh(['employee.user']);
    }

    #[Override]
    public function destroy(int $branchId, int $id): void
    {
        $bonus = $this->ownRow($branchId, $id);
        $this->refuseAutoEarned($bonus);

        $bonus->delete();
    }

    /**
     * 404 rather than 403 for another branch's row: the caller has no business knowing
     * the id exists.
     */
    private function ownRow(int $branchId, int $id): EmployeeLedger
    {
        return EmployeeLedger::where('branch_id', $branchId)->findOrFail($id);
    }

    private function refuseAutoEarned(EmployeeLedger $bonus): void
    {
        if ($bonus->source_type === null) {
            return;
        }

        throw ValidationException::withMessages([
            'bonusId' => "This is a commission earned automatically from {$bonus->source_type} "
                .'and cannot be edited or deleted here. Reverse the operation that earned it instead.',
        ]);
    }
}
```

- [ ] **Step 5: Write the Resource**

`app/Http/Resources/Admin/BonusResource.php`:

```php
<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BonusResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->employee?->user;

        return [
            'bonusId' => $this->id,
            // User has no `name` column — build it. array_filter drops a null middle name
            // so the result never carries a double space.
            'employeeName' => $user
                ? implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name]))
                : null,
            'role' => $this->employee?->job_title,
            'amount' => (float) $this->amount,
            // SYP always. The contract example says USD; spec §1 decision 8 overrides it.
            'currency' => 'SYP',
            'date' => ($this->bonus_date ?? $this->created_at)?->toIso8601ZuluString(),
            'reason' => $this->description,
            'actions' => [
                'editUrl' => config('app.url')."/api/editBonus/{$this->id}",
                'deleteUrl' => config('app.url')."/api/deleteBonus/{$this->id}",
            ],
        ];
    }
}
```

- [ ] **Step 6: Write the FormRequests**

`app/Http/Requests/Admin/StoreBonusRequest.php`:

```php
<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreBonusRequest extends FormRequest
{
    /**
     * No role check. Authorization across this API is auth:sanctum only and is the
     * subject of the next phase (spec §7) — adding a lone check here would be the
     * third copy of an expression that already exists twice.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'role' => ['required', 'string', 'in:Teacher,Employee'],
            'employeeId' => ['required', 'integer', 'exists:employees,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            // Accepted and ignored: ledgers are SYP-new only (spec §1 decision 8).
            // Refused rather than silently dropped if it says anything else.
            'currency' => ['sometimes', 'string', 'in:SYP'],
            'date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'currency.in' => 'Bonuses are recorded in SYP only.',
        ];
    }
}
```

`UpdateBonusRequest` is identical in every rule. Write it out in full rather than extending `StoreBonusRequest` — the two will diverge the first time the contract changes one and not the other.

- [ ] **Step 7: Write the controller**

`app/Http/Controllers/Api/Admin/BonusController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreBonusRequest;
use App\Http\Requests\Admin\UpdateBonusRequest;
use App\Http\Resources\Admin\BonusResource;
use App\Interfaces\Admin\BonusServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BonusController extends Controller
{
    public function __construct(private BonusServiceInterface $bonuses) {}

    public function index(Request $request): JsonResponse
    {
        $bonuses = $this->bonuses->index($this->branchId($request), $request->integer('limit', 10));

        return response()->json([
            'status' => true,
            'message' => 'Bonuses retrieved successfully.',
            'data' => [
                'items' => BonusResource::collection($bonuses->items()),
                'pagination' => [
                    'totalItems' => $bonuses->total(),
                    'pageSize' => $bonuses->perPage(),
                    'currentPage' => $bonuses->currentPage(),
                    'totalPages' => $bonuses->lastPage(),
                    'nextPageUrl' => $bonuses->nextPageUrl(),
                ],
            ],
        ]);
    }

    public function store(StoreBonusRequest $request): JsonResponse
    {
        $bonus = $this->bonuses->store(
            $this->branchId($request),
            $request->integer('employeeId'),
            $request->validated() + ['createdBy' => $request->user()->employee->id],
        );

        return response()->json([
            'status' => true,
            'message' => 'Bonus added successfully.',
            'data' => new BonusResource($bonus->load('employee.user')),
        ]);
    }

    public function update(UpdateBonusRequest $request, int $id): JsonResponse
    {
        $bonus = $this->bonuses->update($this->branchId($request), $id, $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Bonus updated successfully.',
            'data' => new BonusResource($bonus),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->bonuses->destroy($this->branchId($request), $id);

        return response()->json([
            'status' => true,
            'message' => 'Bonus deleted successfully.',
            'data' => ['bonusId' => $id],
        ]);
    }

    /**
     * The InstituteController::branchId() pattern, reused rather than reinvented.
     * `users` has no branch_id — the branch comes from the employee profile.
     */
    private function branchId(Request $request): int
    {
        $branchId = $request->user()->employee?->branch_id;

        abort_if($branchId === null, 403, 'Your account is not linked to a branch.');

        return $branchId;
    }
}
```

- [ ] **Step 8: Register the route and the binding**

In `routes/admin.php`, inside the `auth:sanctum` group:

```php
// Bonuses are commissions — rows in employee_ledgers (spec §5.6). editBonus and
// deleteBonus refuse a row that was earned automatically from a commission_rule.
Route::get('/getBonuses', [BonusController::class, 'index']);
Route::post('/addBonus', [BonusController::class, 'store']);
Route::put('/editBonus/{id}', [BonusController::class, 'update']);
Route::delete('/deleteBonus/{id}', [BonusController::class, 'destroy']);
```

In `AppServiceProvider::register()` — bound straight to the concrete class for now; Task 10 wraps it:

```php
$this->app->bind(BonusServiceInterface::class, BonusService::class);
```

- [ ] **Step 9: Run the tests**

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/BonusEndpointsTest.php
```

Expected: PASS, 10 tests. Restart-then-clear, in that order — Octane holds the old classes otherwise.

- [ ] **Step 10: Commit**

```bash
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin/BonusEndpointsTest.php
git commit -m "feat(admin): bonuses over the commission ledger, auto-earned rows protected (Finanace, task 3)"
```

**Never run pint on a Secretary path.**

---

### Task 4: Payroll — 4 endpoints

**Files:**
- Create: `app/Interfaces/Admin/AdminPayrollServiceInterface.php`, `app/Services/Admin/AdminPayrollService.php`
- Create: `app/Http/Controllers/Api/Admin/AdminPayrollController.php`
- Create: `app/Http/Requests/Admin/GetAdminPayrollRequest.php`, `app/Http/Requests/Admin/GetPayrollDetailsRequest.php`
- Create: `app/Http/Resources/Admin/PayrollLineResource.php`
- Modify: `routes/admin.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/AdminPayrollEndpointsTest.php`

**Interfaces:**
- Consumes: `language_session_durations` from Task 1; `routes/admin.php` from Task 2.
- Produces: `AdminPayrollServiceInterface` with
  `index(int $branchId, string $month, string $role, int $perPage = 10): array` returning `['items' => array, 'totals' => array, 'paginator' => LengthAwarePaginator]`,
  `details(int $branchId, int $teacherId, string $month): array`,
  `approve(int $branchId, int $reportId, int $employeeId): array`,
  `confirmFunds(int $branchId, int $reportId, int $employeeId): array`.

**Read spec §3 in full before writing a line.** It is the section this task exists to implement and the one most likely to be misread.

The model, restated so it cannot be got wrong:

```
grossTotal = total_singular_sessions × plural_session_price
           + total_plural_sessions   × dual_session_price      <- sessions PAY

totalHours = Σ (duration_minutes of each ATTENDED session's language) ÷ 60
hourRate   = grossTotal ÷ totalHours   (0 when totalHours is 0)   <- hours are REPORTED
```

There is no stored hourly rate and this task must not add one.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Admin/AdminPayrollEndpointsTest.php`. The fixture must be written out explicitly so every asserted number is traceable — assert **numbers**, never merely that a key is present:

```php
/**
 * Fixture, stated once so every expected figure below is checkable by hand:
 *
 *   language "English", session duration 60 minutes
 *   teacher Ahmad Ali, plural_session_price 12000, dual_session_price 20000
 *   teacher_payrolls row for 11/2025: singular 12, plural 30,
 *                                     deductions 6000, status 'approved'
 *
 *   grossTotal = 12 × 12000 + 30 × 20000 = 144000 + 600000 = 744000
 *   4 attended 60-minute sessions in the month -> totalHours = 4
 *   hourRate   = 744000 / 4 = 186000
 *   netSalary  = 744000 - 6000 = 738000
 */
public function test_gross_is_sessions_times_their_own_prices(): void
{
    Sanctum::actingAs($this->user);

    $response = $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher');

    $response->assertOk()
        ->assertJsonPath('message', 'Payroll summary retrieved successfully.')
        ->assertJsonPath('data.period', 'Nov-2025')
        ->assertJsonPath('data.role', 'Teacher')
        ->assertJsonPath('data.items.0.grossTotal', 744000.0)
        ->assertJsonPath('data.items.0.netSalary', 738000.0)
        ->assertJsonPath('data.items.0.currency', 'SYP');
}

/** The owner-requested breakdown of spec §3 — beyond the contract, deliberately. */
public function test_the_session_breakdown_is_returned_with_counts_and_unit_prices(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->assertJsonPath('data.items.0.sessions.singular.count', 12)
        ->assertJsonPath('data.items.0.sessions.singular.unitPrice', 12000.0)
        ->assertJsonPath('data.items.0.sessions.singular.total', 144000.0)
        ->assertJsonPath('data.items.0.sessions.dual.count', 30)
        ->assertJsonPath('data.items.0.sessions.dual.unitPrice', 20000.0)
        ->assertJsonPath('data.items.0.sessions.dual.total', 600000.0);
}

public function test_hours_come_from_the_language_session_duration(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->assertJsonPath('data.items.0.totalHours', 4.0)
        ->assertJsonPath('data.items.0.hourRate', 186000.0);
}

/** hourRate is derived, so it MUST reconcile. This is the assertion that catches a drift. */
public function test_hour_rate_times_hours_reconciles_to_gross(): void
{
    Sanctum::actingAs($this->user);

    $item = $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->json('data.items.0');

    $this->assertEqualsWithDelta(
        $item['grossTotal'], $item['hourRate'] * $item['totalHours'], 0.01);
}

/** A language with no duration row is a configuration gap, not a payroll failure. */
public function test_a_language_without_a_duration_contributes_zero_hours_and_does_not_500(): void
{
    LanguageSessionDuration::where('language_id', $this->english->id)->delete();

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->assertOk()
        ->assertJsonPath('data.items.0.totalHours', 0.0)
        ->assertJsonPath('data.items.0.hourRate', 0.0)
        // Pay is unaffected: sessions, not hours, are what pay.
        ->assertJsonPath('data.items.0.grossTotal', 744000.0);
}

/** Only ATTENDED sessions count. A booking is not work. */
public function test_scheduled_but_unattended_sessions_do_not_add_hours(): void
{
    StudentSessionReservation::create([
        'lesson_plan_id' => $this->lessonPlan->id,
        'student_course_id' => $this->enrolment->id,
        'session_date' => '2025-11-20 09:00:00',
        'session_type' => SessionType::ON_SITE->value,
        'attended' => AttendanceStatus::SCHEDULED->value,
    ]);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->assertJsonPath('data.items.0.totalHours', 4.0);   // unchanged
}

/** The visibility lock PayrollService already enforces, preserved (spec §5.1). */
public function test_draft_rows_are_never_returned(): void
{
    TeacherPayroll::where('teacher_id', $this->teacher->id)->update(['status' => 'draft']);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->assertOk()
        ->assertJsonCount(0, 'data.items');
}

public function test_totals_sum_the_whole_filtered_set_not_just_the_page(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Teacher')
        ->assertJsonPath('data.totals.grossTotal', 744000.0)
        ->assertJsonPath('data.totals.totalHours', 4.0)
        ->assertJsonPath('data.totals.netSalary', 738000.0)
        ->assertJsonPath('data.totals.currency', 'SYP');
}

public function test_the_role_filter_reads_the_employee_table(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getPayroll?month=Nov-2025&role=Employee')
        ->assertOk()
        ->assertJsonPath('data.role', 'Employee');
}

/** The example sends NOV-2025 uppercase where the list sends Nov-2025 (spec §5.1). */
public function test_the_month_parameter_is_case_insensitive(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson("/api/getPayrollDetails/{$this->teacher->id}?month=NOV-2025")
        ->assertOk()
        ->assertJsonPath('data.period', 'NOV 2025');   // space, not hyphen, per the example
}

public function test_details_returns_one_daily_log_per_day_with_a_session(): void
{
    Sanctum::actingAs($this->user);

    $logs = $this->getJson("/api/getPayrollDetails/{$this->teacher->id}?month=Nov-2025")
        ->assertOk()
        ->json('data.dailyLogs');

    $this->assertCount(4, $logs);
    $this->assertSame('2025-11-01', $logs[0]['date']);
    $this->assertSame('Saturday', $logs[0]['day']);
    $this->assertSame(1.0, $logs[0]['hours']);
    $this->assertSame('SYP', $logs[0]['currency']);
}

public function test_another_branchs_payroll_is_not_returned(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson("/api/getPayrollDetails/{$this->otherTeacher->id}?month=Nov-2025")
        ->assertStatus(404);
}

public function test_approve_delegates_to_the_accountant_ladder(): void
{
    $period = PayrollPeriod::create([
        'branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026,
        'approval_status' => PayrollApprovalStatus::PENDING_APPROVAL->value,
        'submitted_by' => $this->employee->id, 'submitted_at' => now(),
    ]);

    Sanctum::actingAs($this->user);

    $this->postJson("/api/approvePayrollReport/{$period->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Payroll report for August 2026 approved successfully.')
        ->assertJsonPath('data.month', 8)
        ->assertJsonPath('data.year', 2026)
        ->assertJsonPath('data.status', 'Approved');

    $this->assertDatabaseHas('payroll_periods', [
        'id' => $period->id,
        'approval_status' => PayrollApprovalStatus::APPROVED->value,
        'approved_by' => $this->employee->id,
    ]);
}

public function test_confirm_funds_delegates_to_the_accountant_ladder(): void
{
    $period = PayrollPeriod::create([
        'branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026,
        'approval_status' => PayrollApprovalStatus::FUNDS_SENT->value,
        'transferred_amount_syp_new' => 500000, 'funds_sent_at' => now(),
    ]);

    Sanctum::actingAs($this->user);

    $this->postJson("/api/confirmPayrollFund/{$period->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Payroll fund confirmed successfully.')
        ->assertJsonPath('data.reportId', $period->id)
        ->assertJsonPath('data.status', 'Fund Confirmed');

    $this->assertDatabaseHas('payroll_periods', [
        'id' => $period->id, 'funds_confirmed_by' => $this->employee->id,
    ]);
}

public function test_approving_a_period_off_the_ladder_is_refused(): void
{
    $draft = PayrollPeriod::create([
        'branch_id' => $this->branch->id, 'month' => 9, 'year' => 2026,
        'approval_status' => PayrollApprovalStatus::DRAFT->value,
    ]);

    Sanctum::actingAs($this->user);

    $this->postJson("/api/approvePayrollReport/{$draft->id}")->assertStatus(422);

    $this->assertDatabaseHas('payroll_periods', [
        'id' => $draft->id, 'approval_status' => PayrollApprovalStatus::DRAFT->value,
    ]);
}
```

Before writing these, read `app/Enums/PayrollApprovalStatus.php` and confirm the case names used above (`PENDING_APPROVAL`, `APPROVED`, `FUNDS_SENT`) match. If they differ, use the real ones — do not add cases.

- [ ] **Step 2: Run to verify they fail**

```bash
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/AdminPayrollEndpointsTest.php
```

Expected: FAIL — 404 on every route.

- [ ] **Step 3: Write the interface**

```php
<?php

namespace App\Interfaces\Admin;

interface AdminPayrollServiceInterface
{
    /** @return array{items: array, totals: array, paginator: \Illuminate\Pagination\LengthAwarePaginator} */
    public function index(int $branchId, string $month, string $role, int $perPage = 10): array;

    public function details(int $branchId, int $teacherId, string $month): array;

    public function approve(int $branchId, int $reportId, int $employeeId): array;

    public function confirmFunds(int $branchId, int $reportId, int $employeeId): array;
}
```

- [ ] **Step 4: Write the hours helper first, and test it in isolation**

The hours calculation is the one piece of new arithmetic. Put it in its own private method so it can be reasoned about alone:

```php
/**
 * Hours worked in a month, from spec §3. Hours are REPORTED, never paid — pay is
 * `total_singular_sessions × plural_session_price + total_plural_sessions ×
 * dual_session_price`, computed separately in gross().
 *
 * A session's length comes from its language (`language_session_durations`), reached
 * through student_course -> courses -> languages. A language with no row contributes
 * 0 minutes rather than aborting: a missing duration is a configuration gap, the same
 * posture StudentFinanceService takes toward a missing commission rule.
 *
 * Only `attended` sessions count. A `scheduled` row is a booking, not work.
 *
 * Returns minutes keyed by 'Y-m-d' so both the monthly total and getPayrollDetails'
 * dailyLogs come from one query rather than two that could disagree.
 *
 * @return array<string, int>  date => minutes
 */
private function minutesByDate(int $teacherId, Carbon $start, Carbon $end): array
{
    $rows = StudentSessionReservation::query()
        ->join('lesson_plans', 'lesson_plans.id', '=', 'student_session_reservations.lesson_plan_id')
        ->join('student_course', 'student_course.id', '=', 'student_session_reservations.student_course_id')
        ->join('courses', 'courses.id', '=', 'student_course.course_id')
        ->leftJoin('language_session_durations', 'language_session_durations.language_id', '=', 'courses.language_id')
        ->where('lesson_plans.teacher_id', $teacherId)
        ->where('student_session_reservations.attended', AttendanceStatus::ATTENDED->value)
        ->whereDate('student_session_reservations.session_date', '>=', $start->toDateString())
        ->whereDate('student_session_reservations.session_date', '<=', $end->toDateString())
        ->get([
            'student_session_reservations.session_date',
            'language_session_durations.duration_minutes',
        ]);

    $byDate = [];

    foreach ($rows as $row) {
        // leftJoin: a language with no duration row yields null. Coalesce to 0 rather
        // than guessing 60 — an invented length would silently misstate hours.
        $date = Carbon::parse($row->session_date)->toDateString();
        $byDate[$date] = ($byDate[$date] ?? 0) + (int) ($row->duration_minutes ?? 0);
    }

    ksort($byDate);

    return $byDate;
}
```

`leftJoin` is deliberate: an inner join would drop the session entirely and quietly reduce the count, where the left join keeps it and reports 0 minutes.

- [ ] **Step 5: Write the rest of the service**

`app/Services/Admin/AdminPayrollService.php` — the remaining methods:

- `index()` — resolves `M-Y` with `Carbon::createFromFormat('M-Y', ucfirst(strtolower($month)))`, reads `TeacherPayroll` or `EmployeePayroll` by `$role`, **excludes `status = 'draft'`**, joins `TeacherSessionPrice` for the two unit prices, computes gross and the `sessions` block per row, calls `minutesByDate()` per teacher for hours, paginates 10/page, and computes `totals` from a `clone`d query **before** pagination.
- `details()` — same figures for one teacher, plus `dailyLogs` built directly from `minutesByDate()`: one entry per date, `day` from `Carbon::parse($date)->format('l')`, `hours` = minutes ÷ 60, `dailyTotal` = hours × hourRate. `period` is formatted `strtoupper($start->format('M')).' '.$start->year`.
- `approve()` / `confirmFunds()` — inject `AccountantPayrollServiceInterface` in the constructor and delegate. Translate the `M-Y`-free `{reportId}` by loading the `PayrollPeriod`, checking `branch_id`, and calling the Accountant method with the period's own `M-Y` string. Read `AccountantPayrollService::approve()` and `::confirmFunds()` first and match their existing signatures rather than changing them.

Gross, stated once in code:

```php
/**
 * Spec §3, decision 3: singular sessions are paid at plural_session_price and plural
 * sessions at dual_session_price. The names do not line up across the two tables —
 * this is the pairing the owner ruled on, and it is why this is a named method rather
 * than an expression inlined at three call sites.
 */
private function gross(TeacherPayroll $row, ?TeacherSessionPrice $price): array
{
    $singularUnit = (float) ($price?->plural_session_price ?? 0);
    $dualUnit = (float) ($price?->dual_session_price ?? 0);

    $singularCount = (int) $row->total_singular_sessions;
    $dualCount = (int) $row->total_plural_sessions;

    return [
        'singular' => ['count' => $singularCount, 'unitPrice' => $singularUnit,
            'total' => $singularCount * $singularUnit],
        'dual' => ['count' => $dualCount, 'unitPrice' => $dualUnit,
            'total' => $dualCount * $dualUnit],
        'grossTotal' => $singularCount * $singularUnit + $dualCount * $dualUnit,
    ];
}
```

Teacher names are built explicitly from `first_name`/`middle_name`/`last_name` — `$payroll->teacher->user->name` is null and is a long-standing bug in `Admin\PayrollService`. Do not copy it.

- [ ] **Step 6: Write the requests, resource, controller and routes**

`GetAdminPayrollRequest` rules: `month` required, `regex:/^[A-Za-z]{3}-\d{4}$/`; `role` required, `in:Teacher,Employee`; `limit` sometimes integer 1–100. `GetPayrollDetailsRequest`: `month` same regex.

Controller assembles `{status, message, data}` with `pagination` nested **inside** `data` alongside `items` and `totals`. `viewUrl` per item is `config('app.url')."/api/getPayrollDetails/{$teacherId}"` — not the contract's literal `api.schoolplatform.com`.

Routes in `routes/admin.php`:

```php
// Payroll (spec §5.1). Pay is per session; hours and hourRate are derived and reported
// (spec §3). The two POSTs delegate to the Accountant's payroll_periods ladder rather
// than duplicating it — one definition of "approved", one audit trail (spec §4.2).
//
// NOT ROLE-GATED. The contract describes approval and fund confirmation as the
// manager's, and this API still has no authorization layer (spec §7). Top open item.
Route::get('/getPayroll', [AdminPayrollController::class, 'index']);
Route::get('/getPayrollDetails/{teacherId}', [AdminPayrollController::class, 'details']);
Route::post('/approvePayrollReport/{reportId}', [AdminPayrollController::class, 'approve']);
Route::post('/confirmPayrollFund/{reportId}', [AdminPayrollController::class, 'confirmFunds']);
```

Bind `AdminPayrollServiceInterface` to `AdminPayrollService` in `AppServiceProvider::register()`.

- [ ] **Step 7: Run the tests**

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/AdminPayrollEndpointsTest.php
```

Expected: PASS, 15 tests.

- [ ] **Step 8: Verify on SQLite**

```bash
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/AdminPayrollEndpointsTest.php
```

Expected: PASS. The `minutesByDate()` join is the query most likely to differ between engines — if it fails here, that is why.

- [ ] **Step 9: Commit**

```bash
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin/AdminPayrollEndpointsTest.php
git commit -m "feat(admin): payroll with derived hours over the session pay model (Finanace, task 4)"
```

---

### Task 5: Cashbox — 4 endpoints

**Files:**
- Create: `app/Interfaces/Admin/CashboxServiceInterface.php`, `app/Services/Admin/CashboxService.php`
- Create: `app/Http/Controllers/Api/Admin/CashboxController.php`
- Create: `app/Http/Requests/Admin/StoreCashboxTransactionRequest.php`, `app/Http/Requests/Admin/StoreFundHandoverRequest.php`
- Create: `app/Http/Resources/Admin/CashboxTransactionResource.php`
- Modify: `routes/admin.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/CashboxEndpointsTest.php`

**Interfaces:**
- Consumes: `routes/admin.php` from Task 2.
- Produces: `CashboxServiceInterface` with
  `index(int $branchId, int $employeeId, int $perPage = 10): array`,
  `storeTransaction(int $branchId, int $employeeId, array $data): AdminTreasuryLog`,
  `handover(int $branchId, int $employeeId, array $data): array`,
  `accountantCashbox(int $branchId, int $perPage = 10): array`.

Read spec §5.2 before starting. **This task moves money.** Every write is inside `DB::transaction()` and the balance and the log row move together or not at all.

`/cashbox/handover` is the one endpoint in this phase with **no contract** — no request body, no response example. Its shape is inferred (spec §8 item 2). Say so in a docblock on the service method so the next reader knows it is not authoritative.

- [ ] **Step 1: Write the failing tests**

Key cases, in `tests/Feature/Admin/CashboxEndpointsTest.php`:

```php
public function test_index_returns_the_summary_and_the_four_column_split(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getCashbox')
        ->assertOk()
        ->assertJsonPath('message', 'Cashbox data retrieved successfully.')
        ->assertJsonPath('data.summary.currentBalanceSYP', 7900000.0)
        ->assertJsonPath('data.items.0.receiptsSYP', 650000.0)
        // Three of the four money columns are null on any given row.
        ->assertJsonPath('data.items.0.paymentsSYP', null)
        ->assertJsonPath('data.items.0.receiptsUSD', null);
}

public function test_todays_transaction_count_counts_only_today(): void
{
    AdminTreasuryLog::create([
        'branch_id' => $this->branch->id,
        'admin_treasury_id' => $this->treasury->id,
        'employee_id' => $this->employee->id,
        'transaction_type' => TreasuryLogType::INCOME->value,
        'amount' => 1000,
        'description' => 'Three days ago',
        'created_at' => now()->subDays(3),
        'updated_at' => now()->subDays(3),
    ]);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getCashbox')
        ->assertJsonPath('data.summary.todayTransactionsCount', 2);
}

public function test_a_receipt_credits_the_balance_and_writes_one_log_row(): void
{
    $before = $this->treasury->balance;

    Sanctum::actingAs($this->user);

    $this->postJson('/api/addTransaction', [
        'transactionType' => 'Receipt', 'amount' => 650000, 'currency' => 'SYP',
        'paymentStatus' => 'Paid', 'date' => '2025-08-11', 'description' => 'Course payment',
    ])->assertOk()->assertJsonPath('message', 'Transaction added successfully.');

    $this->assertEqualsWithDelta($before + 650000, $this->treasury->fresh()->balance, 0.01);
    $this->assertDatabaseHas('admin_treasury_logs', [
        'admin_treasury_id' => $this->treasury->id,
        'transaction_type' => TreasuryLogType::INCOME->value,
        'amount' => 650000, 'description' => 'Course payment',
    ]);
}

public function test_a_payment_debits_the_balance(): void
{
    $before = $this->treasury->fresh()->balance;

    Sanctum::actingAs($this->user);

    $this->postJson('/api/addTransaction', [
        'transactionType' => 'Payment', 'amount' => 20000, 'currency' => 'SYP',
        'paymentStatus' => 'Paid', 'date' => '2025-08-11', 'description' => 'Daily expenses',
    ])->assertOk();

    $this->assertEqualsWithDelta($before - 20000, $this->treasury->fresh()->balance, 0.01);
    $this->assertDatabaseHas('admin_treasury_logs', [
        'admin_treasury_id' => $this->treasury->id,
        'transaction_type' => TreasuryLogType::EXPENSE->value,
        'amount' => 20000, 'description' => 'Daily expenses',
    ]);
}

/** The balance and the log row move together or neither does. */
public function test_a_failed_transaction_leaves_the_balance_untouched(): void
{
    $before = $this->treasury->fresh()->balance;

    Sanctum::actingAs($this->user);

    $this->postJson('/api/addTransaction', [
        'transactionType' => 'Receipt', 'amount' => -5, 'currency' => 'SYP',
        'paymentStatus' => 'Paid', 'date' => '2025-08-11', 'description' => 'bad',
    ])->assertStatus(422);

    $this->assertEqualsWithDelta($before, $this->treasury->fresh()->balance, 0.01);
    $this->assertDatabaseCount('admin_treasury_logs', $this->logCountBefore);
}

/** Handover: main treasury (the accountant's) -> admin treasury. Debit and credit once. */
public function test_handover_moves_cash_from_the_main_treasury_to_the_admin_treasury(): void
{
    $mainBefore = $this->mainTreasury->balance;
    $adminBefore = $this->treasury->balance;

    Sanctum::actingAs($this->user);

    $this->postJson('/api/cashbox/handover', [
        'amount' => 300000, 'currency' => 'SYP', 'description' => 'End of day handover',
    ])->assertOk();

    $this->assertEqualsWithDelta($mainBefore - 300000, $this->mainTreasury->fresh()->balance, 0.01);
    $this->assertEqualsWithDelta($adminBefore + 300000, $this->treasury->fresh()->balance, 0.01);

    // Exactly one log row on each side — not two, not zero.
    $this->assertDatabaseCount('main_treasury_logs', $this->mainLogsBefore + 1);
    $this->assertDatabaseCount('admin_treasury_logs', $this->adminLogsBefore + 1);
}

public function test_handover_refuses_more_than_the_main_treasury_holds(): void
{
    $mainBefore = $this->mainTreasury->balance;

    Sanctum::actingAs($this->user);

    $this->postJson('/api/cashbox/handover', [
        'amount' => $mainBefore + 1, 'currency' => 'SYP', 'description' => 'too much',
    ])->assertStatus(422);

    $this->assertEqualsWithDelta($mainBefore, $this->mainTreasury->fresh()->balance, 0.01);
}

public function test_accountant_cashbox_reads_the_main_treasury_not_the_admins(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/finance/accountant-cashbox')
        ->assertOk()
        ->assertJsonPath('message', 'Cashbox data retrieved successfully.')
        ->assertJsonPath('data.summary.currentBalanceSYP', (float) $this->mainTreasury->balance);
}

public function test_accountant_cashbox_is_read_only_for_another_branch(): void
{
    // The caller's branch only — a cashbox is not cross-branch like the shipping board.
    Sanctum::actingAs($this->otherUser);

    $this->getJson('/api/finance/accountant-cashbox')
        ->assertOk()
        ->assertJsonPath('data.summary.currentBalanceSYP', (float) $this->otherMainTreasury->balance);
}
```

- [ ] **Step 2: Run to verify they fail**

```bash
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/CashboxEndpointsTest.php
```

Expected: FAIL — 404 on every route.

- [ ] **Step 3: Write the interface and service**

The handover method, which is the part with no contract behind it:

```php
/**
 * The accountant handing the day's cash up to the admin (spec §1 decision 11).
 *
 * ⚠️ INFERRED, NOT CONTRACTED. The Postman entry for POST /api/cashbox/handover has
 * no request body and no response example at all. The direction, the body below and
 * the response shape were all read off the adjacency of GET /finance/accountant-cashbox
 * in the same folder. Spec §8 item 2 records this. Expect it to be reshaped.
 *
 * Debits the branch's main treasury (the accountant's) and credits the admin's, with
 * one log row on each side, inside one transaction. A handover larger than the main
 * treasury holds is refused: a negative treasury is not a state this system has a
 * meaning for.
 */
public function handover(int $branchId, int $employeeId, array $data): array
{
    return DB::transaction(function () use ($branchId, $employeeId, $data) {
        // lockForUpdate is a no-op on SQLite (CI) and load-bearing on MySQL. Both
        // treasuries are locked in a fixed order — main first, then admin — so two
        // concurrent handovers cannot deadlock against each other.
        $main = MainTreasury::where('branch_id', $branchId)
            ->where('is_active', true)->lockForUpdate()->firstOrFail();
        $admin = AdminTreasury::where('branch_id', $branchId)
            ->where('is_active', true)->lockForUpdate()->firstOrFail();

        $amount = (float) $data['amount'];

        if ($amount > (float) $main->balance) {
            throw ValidationException::withMessages([
                'amount' => 'The accountant cashbox holds only '.$main->balance.' SYP.',
            ]);
        }

        $description = $data['description'] ?? 'Cash handover to the admin treasury';

        MainTreasuryLog::create([
            'branch_id' => $branchId, 'treasury_id' => $main->id,
            'employee_id' => $employeeId,
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'amount' => $amount, 'description' => $description,
        ]);
        AdminTreasuryLog::create([
            'branch_id' => $branchId, 'admin_treasury_id' => $admin->id,
            'employee_id' => $employeeId,
            'transaction_type' => TreasuryLogType::INCOME->value,
            'amount' => $amount, 'description' => $description,
        ]);

        $main->decrement('balance', $amount);
        $admin->increment('balance', $amount);

        return [
            'amount' => $amount, 'currency' => 'SYP',
            'accountantBalanceSYP' => (float) $main->fresh()->balance,
            'adminBalanceSYP' => (float) $admin->fresh()->balance,
            'handedOverAt' => now()->toDateTimeString(),
        ];
    });
}
```

`storeTransaction()` follows the same shape against one treasury: `Receipt` → `TreasuryLogType::INCOME` and `increment`, `Payment` → `EXPENSE` and `decrement`, log row and balance inside one transaction.

`index()` and `accountantCashbox()` both return `array{summary: array, paginator: LengthAwarePaginator}`. `summary.currentBalanceSYP` is the treasury row's `balance`; `usdBalance` sums `paid_usd` on the branch's `main_treasury_logs` (the cashbox keeps USD — spec §1 decision 9); `todayTransactionsCount` counts logs with `whereDate('created_at', today())`.

- [ ] **Step 4: Write the resource, requests, controller and routes**

`CashboxTransactionResource` maps one log row into the contract's four-column split — exactly one of `receiptsSYP`/`receiptsUSD`/`paymentsSYP`/`paymentsUSD` is non-null, chosen by `transaction_type` and whether the row carries USD:

```php
$isReceipt = $this->transaction_type === TreasuryLogType::INCOME->value;
$usd = (float) ($this->paid_usd ?? 0);

return [
    'transactionId' => 'trx-'.$this->id,
    'date' => $this->created_at?->toDateString(),
    'receiptsSYP' => $isReceipt && $usd <= 0 ? (float) $this->amount : null,
    'receiptsUSD' => $isReceipt && $usd > 0 ? $usd : null,
    'paymentsSYP' => ! $isReceipt && $usd <= 0 ? (float) $this->amount : null,
    'paymentsUSD' => ! $isReceipt && $usd > 0 ? $usd : null,
    'description' => $this->description,
    'isPaid' => $this->is_paid ?? null,
];
```

`admin_treasury_logs` has no `paid_usd` or `is_paid` column; both resolve to null there and that matches the contract, where `isPaid` is `true` on one row and `null` on the rest. Do not add columns for them.

`StoreCashboxTransactionRequest` rules: `transactionType` required `in:Receipt,Payment`; `amount` required numeric `min:0.01`; `currency` required `in:SYP,USD`; `paymentStatus` sometimes `in:Paid,Unpaid`; `date` required date; `description` required string max 500.

`StoreFundHandoverRequest` rules: `amount` required numeric `min:0.01`; `currency` sometimes `in:SYP`; `description` sometimes string max 500.

Routes:

```php
// Cashbox (spec §5.2). NOT cached — a stale balance is a money bug, not a slow page.
Route::get('/getCashbox', [CashboxController::class, 'index']);
Route::post('/addTransaction', [CashboxController::class, 'storeTransaction']);
// ⚠️ The contract for this one is EMPTY — body, direction and response are inferred
// from the endpoint beside it (spec §8 item 2).
Route::post('/cashbox/handover', [CashboxController::class, 'handover']);
Route::get('/finance/accountant-cashbox', [CashboxController::class, 'accountantCashbox']);
```

- [ ] **Step 5: Run the tests on both engines**

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/CashboxEndpointsTest.php
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/CashboxEndpointsTest.php
```

Expected: PASS on both, 9 tests.

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin/CashboxEndpointsTest.php
git commit -m "feat(admin): cashbox transactions and the accountant fund handover (Finanace, task 5)"
```

---

### Task 6: Reports — 3 read endpoints

**Files:**
- Create: `app/Interfaces/Admin/ReportsServiceInterface.php`, `app/Services/Admin/ReportsService.php`
- Create: `app/Http/Controllers/Api/Admin/ReportsController.php`
- Create: `app/Http/Requests/Admin/GetInventoryReportsRequest.php`
- Create: `app/Http/Resources/Admin/FinancialReportResource.php`, `app/Http/Resources/Admin/InventoryReportResource.php`
- Modify: `routes/admin.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/ReportsEndpointsTest.php`

**Interfaces:**
- Consumes: `routes/admin.php` from Task 2.
- Produces: `ReportsServiceInterface` with `overview(int $branchId): array`, `financial(int $branchId, int $perPage = 10): LengthAwarePaginator`, `inventory(int $branchId, string $filter, int $perPage = 10): LengthAwarePaginator`. **Task 7 adds six more methods to this same interface** — announcements and complaints — because the Postman folder groups them (spec §4.1). Leave the interface open for them.

Read spec §5.3 (first three rows) before starting.

**All figures are SYP, not the contract's USD** (spec §1 decision 9).

- [ ] **Step 1: Write the failing tests**

```php
public function test_overview_returns_four_cards_and_two_twelve_month_charts(): void
{
    Sanctum::actingAs($this->user);

    $response = $this->getJson('/api/getReportsOverview');

    $response->assertOk()
        ->assertJsonPath('message', 'Reports overview retrieved successfully.')
        ->assertJsonPath('data.cards.totalStudents.value', 3)
        ->assertJsonPath('data.cards.totalTeachers.value', 2)
        ->assertJsonPath('data.cards.totalRevenue.currency', 'SYP')
        ->assertJsonCount(12, 'data.charts.studentGrowth')
        ->assertJsonCount(12, 'data.charts.revenue');
}

/** A prior month of zero must not produce infinity or a division error. */
public function test_percentage_change_is_zero_when_the_prior_month_was_zero(): void
{
    MainTreasuryLog::query()->delete();

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getReportsOverview')
        ->assertOk()
        ->assertJsonPath('data.cards.totalRevenue.value', 0.0)
        ->assertJsonPath('data.cards.totalRevenue.percentageChange', 0);
}

public function test_financial_reports_compute_profit_as_revenue_minus_expenses(): void
{
    Sanctum::actingAs($this->user);

    $item = $this->getJson('/api/getFinancialReports')
        ->assertOk()
        ->assertJsonPath('message', 'Financial reports retrieved successfully.')
        ->json('data.items.0');

    $this->assertSame($item['revenue'] - $item['expenses'], $item['profit']);
    $this->assertSame('SYP', $item['currency']);
    $this->assertMatchesRegularExpression('/^fin-\d{6}$/', $item['reportId']);
}

public function test_inventory_report_renders_the_change_with_an_explicit_sign(): void
{
    Sanctum::actingAs($this->user);

    $items = $this->getJson('/api/getInventoryReports?filter=Monthly')
        ->assertOk()
        ->assertJsonPath('data.filter', 'Monthly')
        ->json('data.items');

    $this->assertSame('+20', $items[0]['change']);
    $this->assertSame('-5', $items[1]['change']);
}

public function test_inventory_status_reflects_the_stock_level(): void
{
    Sanctum::actingAs($this->user);

    $items = $this->getJson('/api/getInventoryReports?filter=Monthly')->json('data.items');

    $this->assertSame('Available', $items[0]['status']);    // qty 50
    $this->assertSame('Low Stock', $items[1]['status']);    // qty 10
    $this->assertSame('Out of Stock', $items[2]['status']); // qty 0
}

public function test_an_unknown_filter_is_refused(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getInventoryReports?filter=Hourly')->assertStatus(422);
}

public function test_the_filter_defaults_to_monthly(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getInventoryReports')->assertJsonPath('data.filter', 'Monthly');
}

public function test_reports_are_scoped_to_the_callers_branch(): void
{
    Sanctum::actingAs($this->otherUser);

    $this->getJson('/api/getReportsOverview')
        ->assertJsonPath('data.cards.totalStudents.value', 0);
}
```

- [ ] **Step 2: Run to verify they fail; then implement**

Implementation notes that are easy to get wrong:

- The 12-month charts must produce **12 entries even for months with no data** — build the month list with a `CarbonPeriod` and left-join the aggregates onto it, rather than grouping the query and returning whatever it found. A missing month is `0`, not an absent key.
- Group by year+month in PHP after fetching, or with `whereBetween` per month. **Do not use `MONTH()`/`YEAR()` SQL functions** — they exist on both engines but `DATE_FORMAT` does not, and a later edit will reach for it. Fetch the rows and group in PHP; the volumes here are a branch-month of treasury logs.
- `percentageChange`: `$prior > 0 ? round((($current - $prior) / $prior) * 100) : 0`. The guard is the point of the test above.
- `status` thresholds: `0` → `Out of Stock`; `<= 10` → `Low Stock`; otherwise `Available`. Put the threshold in a named constant, not a magic number at two call sites.
- `change` sign: `sprintf('%+d', $net)` gives `+20` and `-5` — but check `%+d` renders `0` as `+0`, and decide (return `+0`; it is a real signed zero movement and the frontend renders it fine).

- [ ] **Step 3: Register routes and binding, run tests on both engines, commit**

```php
// Reports (spec §5.3). All SYP, overriding the contract's USD (decision 9).
// These three are the cached reads of spec §4.5 — Task 10 wraps them.
Route::get('/getReportsOverview', [ReportsController::class, 'overview']);
Route::get('/getFinancialReports', [ReportsController::class, 'financial']);
Route::get('/getInventoryReports', [ReportsController::class, 'inventory']);
```

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/ReportsEndpointsTest.php
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/ReportsEndpointsTest.php
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin/ReportsEndpointsTest.php
git commit -m "feat(admin): the three report reads, computed in SYP (Finanace, task 6)"
```

---

### Task 7: Announcements and complaints — 6 endpoints

**Files:**
- Modify: `app/Interfaces/Admin/ReportsServiceInterface.php`, `app/Services/Admin/ReportsService.php`, `app/Http/Controllers/Api/Admin/ReportsController.php`
- Create: `app/Http/Requests/Admin/StoreAnnouncementRequest.php`, `app/Http/Requests/Admin/UpdateAnnouncementRequest.php`, `app/Http/Requests/Admin/ResolveComplaintRequest.php`
- Create: `app/Http/Resources/Admin/AnnouncementResource.php`, `app/Http/Resources/Admin/ComplaintResource.php`
- Modify: `routes/admin.php`
- Test: `tests/Feature/Admin/AnnouncementEndpointsTest.php`, `tests/Feature/Admin/ComplaintEndpointsTest.php`

**Interfaces:**
- Consumes: `ReportsServiceInterface` from Task 6.
- Produces: six more methods on it —
  `complaints(int $branchId, int $perPage = 10): LengthAwarePaginator`,
  `resolveComplaint(int $branchId, int $id, string $status, int $employeeId): Complaint`,
  `announcements(int $branchId): Collection`,
  `storeAnnouncement(int $branchId, int $adminUserId, array $data): Announcement`,
  `updateAnnouncement(int $branchId, int $id, array $data): Announcement`,
  `deleteAnnouncement(int $branchId, int $id): void`.

Read spec §5.3 (last six rows) before starting.

**Two things here differ from every other list in this phase:**
1. `getAnnouncements` has **no `pagination` block** in the contract — its `data` holds `items` only. Honour that.
2. `announcements.branch_id` is **nullable** for institute-wide posts, so the read returns the caller's branch **plus the global rows**. It is the one read in this phase that deliberately crosses the branch boundary.

- [ ] **Step 1: Write the failing tests**

```php
public function test_announcements_include_global_rows_as_well_as_the_branchs(): void
{
    Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
        'title' => 'Branch notice', 'description' => 'local']);
    Announcement::create(['branch_id' => null, 'admin_id' => $this->user->id,
        'title' => 'Institute notice', 'description' => 'global']);
    Announcement::create(['branch_id' => $this->otherBranch->id, 'admin_id' => $this->otherUser->id,
        'title' => 'Other branch', 'description' => 'not mine']);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getAnnouncements')
        ->assertOk()
        ->assertJsonPath('message', 'Announcements retrieved successfully.')
        ->assertJsonCount(2, 'data.items');
}

/** The contract's example has items and NOTHING else under data. */
public function test_the_announcements_response_carries_no_pagination_block(): void
{
    Sanctum::actingAs($this->user);

    $data = $this->getJson('/api/getAnnouncements')->json('data');

    $this->assertSame(['items'], array_keys($data));
}

public function test_store_stamps_the_posting_admin(): void
{
    Sanctum::actingAs($this->user);

    $this->postJson('/api/addAnnouncement', [
        'title' => 'New English Course', 'date' => '2026-05-05', 'status' => 'Active',
        'content' => 'Registration is now open for English B2 course.',
    ])->assertOk()->assertJsonPath('message', 'Announcement added successfully.');

    $this->assertDatabaseHas('announcements', [
        'title' => 'New English Course', 'admin_id' => $this->user->id,
        'branch_id' => $this->branch->id,
    ]);
}

public function test_delete_is_a_soft_delete(): void
{
    $a = Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
        'title' => 'Doomed', 'description' => 'x']);

    Sanctum::actingAs($this->user);

    $this->deleteJson("/api/deleteAnnouncement/{$a->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Announcement deleted successfully.')
        ->assertJsonPath('data.announcementId', $a->id);

    $this->assertSoftDeleted('announcements', ['id' => $a->id]);
}

public function test_editing_another_branchs_announcement_is_refused(): void
{
    $foreign = Announcement::create(['branch_id' => $this->otherBranch->id,
        'admin_id' => $this->otherUser->id, 'title' => 'Theirs', 'description' => 'x']);

    Sanctum::actingAs($this->user);

    $this->putJson("/api/editAnnouncement/{$foreign->id}", [
        'title' => 'Hijacked', 'date' => '2026-05-05', 'status' => 'Active', 'content' => 'x',
    ])->assertStatus(404);

    $this->assertDatabaseHas('announcements', ['id' => $foreign->id, 'title' => 'Theirs']);
}

public function test_complaints_build_the_complainant_name_explicitly(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getComplaints')
        ->assertOk()
        ->assertJsonPath('message', 'Complaints retrieved successfully.')
        // User has no `name` column; a null here means someone reached for $user->name.
        ->assertJsonPath('data.items.0.userName', 'John Smith');
}

public function test_complaint_status_is_title_cased_from_the_enum(): void
{
    Sanctum::actingAs($this->user);

    $statuses = collect($this->getJson('/api/getComplaints')->json('data.items'))
        ->pluck('status')->all();

    $this->assertContains('Pending', $statuses);
    $this->assertContains('Resolved', $statuses);
}

public function test_resolving_a_complaint_stamps_the_resolver_and_the_time(): void
{
    Sanctum::actingAs($this->user);

    $this->patchJson("/api/resolveComplaint/{$this->pendingComplaint->id}", [
        'status' => 'Resolved',
    ])->assertOk()
      ->assertJsonPath('message', 'Complaint status updated to resolved.')
      ->assertJsonPath('data.status', 'Resolved');

    $complaint = $this->pendingComplaint->fresh();
    $this->assertSame('resolved', $complaint->status);
    $this->assertSame($this->employee->id, $complaint->resolved_by);
    $this->assertNotNull($complaint->resolved_at);
}

public function test_an_unknown_complaint_status_is_refused(): void
{
    Sanctum::actingAs($this->user);

    $this->patchJson("/api/resolveComplaint/{$this->pendingComplaint->id}", [
        'status' => 'Vanished',
    ])->assertStatus(422);

    $this->assertSame('pending', $this->pendingComplaint->fresh()->status);
}
```

- [ ] **Step 2: Run to verify they fail; then implement**

`ResolveComplaintRequest` rules: `status` required, `in:Pending,Investigating,Resolved,Dismissed`, lowercased in the service before writing so the enum matches. `resolved_by` takes the **employee** id (the column constrains `employees`, not `users`) and `resolved_at` is set only when the new status is `resolved`.

Announcement `status` is `Active`/`Inactive` derived from soft-delete state and the date; there is no status column. Write that derivation in one private method with a docblock saying so, so nobody adds a column later looking for it.

- [ ] **Step 3: Register routes, run tests on both engines, commit**

```php
// Complaints and announcements (spec §5.3). These sit on ReportsService because the
// Postman folder groups them there (spec §4.1) — they are not reports, and the
// permissions phase will want them in three separate permission groups.
Route::get('/getComplaints', [ReportsController::class, 'complaints']);
Route::patch('/resolveComplaint/{id}', [ReportsController::class, 'resolveComplaint']);

// The read deliberately crosses the branch boundary: announcements.branch_id is
// nullable for institute-wide posts, so the caller sees their branch PLUS the globals.
Route::get('/getAnnouncements', [ReportsController::class, 'announcements']);
Route::post('/addAnnouncement', [ReportsController::class, 'storeAnnouncement']);
Route::put('/editAnnouncement/{id}', [ReportsController::class, 'updateAnnouncement']);
Route::delete('/deleteAnnouncement/{id}', [ReportsController::class, 'deleteAnnouncement']);
```

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/AnnouncementEndpointsTest.php tests/Feature/Admin/ComplaintEndpointsTest.php
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/AnnouncementEndpointsTest.php tests/Feature/Admin/ComplaintEndpointsTest.php
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin
git commit -m "feat(admin): announcement CRUD and complaint triage (Finanace, task 7)"
```

---

### Task 8: Schedule — 4 endpoints

**Files:**
- Create: `app/Interfaces/Admin/ScheduleServiceInterface.php`, `app/Services/Admin/ScheduleService.php`
- Create: `app/Http/Controllers/Api/Admin/ScheduleController.php`
- Create: `app/Http/Requests/Admin/GetScheduleSessionsRequest.php`, `app/Http/Requests/Admin/StoreHolidayRequest.php`
- Create: `app/Http/Resources/Admin/ScheduleSessionResource.php`, `app/Http/Resources/Admin/AppointmentResource.php`
- Modify: `routes/admin.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/ScheduleEndpointsTest.php`

**Interfaces:**
- Consumes: `language_session_durations` from Task 1 (for `endTime`); `routes/admin.php` from Task 2.
- Produces: `ScheduleServiceInterface` with
  `sessions(int $branchId, string $date): array`,
  `appointments(int $branchId, int $perPage = 10): LengthAwarePaginator`,
  `holidays(int $branchId, int $perPage = 10): array`,
  `storeHoliday(int $branchId, array $data): Holiday`.

Read spec §5.4 before starting.

**Three shape mismatches between the contract and the schema, all resolved in the service, not the database:**
1. `endTime` does not exist. It is `session_date`'s time plus the language's `duration_minutes` (Task 1).
2. `courseCode` does not exist. It is synthesised from language + level (`ENG-B1`).
3. `holidays` stores `start_date`/`end_date`; the contract shows a single `date`. **A multi-day holiday returns one item per day it spans**, so the calendar renders correctly — this is why `holidays()` returns an array rather than a paginator of rows.

- [ ] **Step 1: Write the failing tests**

```php
public function test_sessions_end_time_is_start_plus_the_language_duration(): void
{
    // English -> 60 minutes; the fixture session starts 09:00.
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getScheduleSessions?date=2026-12-07')
        ->assertOk()
        ->assertJsonPath('message', 'Sessions schedule retrieved successfully.')
        ->assertJsonPath('data.date', '2026-12-07')
        ->assertJsonPath('data.sessions.0.startTime', '09:00')
        ->assertJsonPath('data.sessions.0.endTime', '10:00');
}

public function test_a_ninety_minute_language_ends_ninety_minutes_later(): void
{
    LanguageSessionDuration::where('language_id', $this->english->id)
        ->update(['duration_minutes' => 90]);

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getScheduleSessions?date=2026-12-07')
        ->assertJsonPath('data.sessions.0.endTime', '10:30');
}

/** A language with no duration row must not produce a null or a crash. */
public function test_a_session_without_a_language_duration_reports_endtime_equal_to_start(): void
{
    LanguageSessionDuration::where('language_id', $this->english->id)->delete();

    Sanctum::actingAs($this->user);

    $this->getJson('/api/getScheduleSessions?date=2026-12-07')
        ->assertOk()
        ->assertJsonPath('data.sessions.0.endTime', '09:00');
}

public function test_the_teacher_roster_is_the_branchs(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getScheduleSessions?date=2026-12-07')
        ->assertJsonCount(2, 'data.teachers')
        ->assertJsonPath('data.teachers.0.teacherName', 'Samer Haddad');
}

public function test_only_that_days_sessions_are_returned(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getScheduleSessions?date=2026-12-08')
        ->assertOk()
        ->assertJsonCount(0, 'data.sessions');
}

public function test_a_missing_date_is_refused(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getScheduleSessions')->assertStatus(422);
}

public function test_appointments_map_the_column_names_the_contract_uses(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getAppointments')
        ->assertOk()
        ->assertJsonPath('message', 'Appointments retrieved successfully.')
        ->assertJsonPath('data.items.0.name', 'John Smith')      // <- appointer_name
        ->assertJsonPath('data.items.0.time', '14:00')           // <- appointment_hour
        ->assertJsonPath('data.items.0.type', 'Interview');      // hardcoded, spec §8 item 3
}

/** A multi-day holiday becomes one item per day (spec §5.4). */
public function test_a_multi_day_holiday_is_expanded_into_one_item_per_day(): void
{
    Holiday::create(['branch_id' => $this->branch->id, 'holiday_name' => 'Eid',
        'start_date' => '2026-05-01', 'end_date' => '2026-05-03']);

    Sanctum::actingAs($this->user);

    $items = $this->getJson('/api/getHolidays')->assertOk()->json('data.items');

    $eid = array_values(array_filter($items, fn ($i) => $i['holidayName'] === 'Eid'));
    $this->assertCount(3, $eid);
    $this->assertSame('2026-05-01', $eid[0]['date']);
    $this->assertSame('2026-05-03', $eid[2]['date']);
}

public function test_a_single_day_holiday_returns_one_item(): void
{
    Sanctum::actingAs($this->user);

    $items = $this->getJson('/api/getHolidays')->json('data.items');
    $labor = array_values(array_filter($items, fn ($i) => $i['holidayName'] === 'Labor Day'));

    $this->assertCount(1, $labor);
    $this->assertSame('2026-05-01', $labor[0]['date']);
}

public function test_adding_a_holiday_writes_the_single_date_to_both_columns(): void
{
    Sanctum::actingAs($this->user);

    $this->postJson('/api/addHoliday', [
        'date' => '2026-05-01', 'holidayName' => 'Labor Day',
    ])->assertOk()->assertJsonPath('message', 'Holiday added successfully.');

    $this->assertDatabaseHas('holidays', [
        'holiday_name' => 'Labor Day',
        'start_date' => '2026-05-01', 'end_date' => '2026-05-01',
        'branch_id' => $this->branch->id,
    ]);
}
```

- [ ] **Step 2: Run to verify they fail; then implement**

`courseCode` synthesis — one method, documented:

```php
/**
 * The contract shows a `courseCode` like "ENG-B1". No such column exists, on courses
 * or anywhere else. It is built here from the first three letters of the language and
 * the level name. Synthesised, not stored: two courses in the same language and level
 * produce the same code, which is fine for a schedule label and would not be fine as
 * an identifier. Never use it as a key.
 */
private function courseCode(Course $course): string
{
    $language = strtoupper(substr($course->language?->name ?? '???', 0, 3));

    return $language.'-'.($course->level?->name ?? '?');
}
```

`endTime`: `Carbon::parse($session->session_date)->addMinutes($minutes)->format('H:i')`, where `$minutes` is the language's `duration_minutes` **or 0** when absent — never a guessed 60.

`appointments()` reads `manager_appointments` for the branch. `type` is the literal `'Interview'`; give it a docblock pointing at spec §8 item 3 so the next reader knows the column is missing rather than assuming the value is meaningful.

`holidays()` expands each row with a `CarbonPeriod` from `start_date` to `end_date`, emitting `['holidayId' => $row->id, 'date' => $day->toDateString(), 'holidayName' => $row->holiday_name]`. Because one row can produce many items, **paginate the expanded array**, not the query — otherwise `totalItems` counts rows and the frontend's page maths breaks.

- [ ] **Step 3: Register routes, run tests on both engines, commit**

```php
// Schedule (spec §5.4). Not cached — date-keyed and it changes hourly. Holidays ARE
// cached (Task 10): they change a few times a year.
Route::get('/getScheduleSessions', [ScheduleController::class, 'sessions']);
Route::get('/getAppointments', [ScheduleController::class, 'appointments']);
Route::get('/getHolidays', [ScheduleController::class, 'holidays']);
Route::post('/addHoliday', [ScheduleController::class, 'storeHoliday']);
```

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/ScheduleEndpointsTest.php
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/ScheduleEndpointsTest.php
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin/ScheduleEndpointsTest.php
git commit -m "feat(admin): the day schedule, appointments and holidays (Finanace, task 8)"
```

---

### Task 9: Registration receipts — 2 endpoints

**Files:**
- Create: `app/Interfaces/Admin/AdminReceiptServiceInterface.php`, `app/Services/Admin/AdminReceiptService.php`
- Create: `app/Http/Controllers/Api/Admin/AdminReceiptController.php`
- Create: `app/Http/Requests/Admin/SendRegistrationReceiptRequest.php`
- Create: `app/Http/Resources/Admin/AdminReceiptResource.php`
- Modify: `routes/admin.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/AdminReceiptEndpointsTest.php`

**Interfaces:**
- Consumes: `registration_receipts` (already shipped, Accountant Phase 4); `routes/admin.php` from Task 2.
- Produces: `AdminReceiptServiceInterface` with
  `index(int $branchId): Collection`,
  `send(int $branchId, array $data): RegistrationReceipt`.

Read spec §5.5 before starting.

**This is the endpoint most able to cause a real money error, and the reason is subtle.** The contract addresses the student **by name** (`"studentName": "Maya Abo Dehn"`) and the course **by name** (`"course": "English B1"`) — not by id. Two students can share a name. Creating a receipt against the wrong student books money to the wrong person.

**The rule: an ambiguous or unmatched name is a 422 with nothing written. Never guess, never take the first match.**

Also note the contract's `getRegistrationReceipts` example is **syntactically invalid JSON** — it has a trailing comma after `items` where a `pagination` block was presumably deleted. The valid reading is `items` only, no pagination (spec §8 item 7).

- [ ] **Step 1: Write the failing tests**

```php
public function test_index_lists_the_branchs_receipts_without_a_pagination_block(): void
{
    Sanctum::actingAs($this->user);

    $response = $this->getJson('/api/getRegistrationReceipts');

    $response->assertOk()
        ->assertJsonPath('message', 'Registration receipts retrieved successfully.')
        ->assertJsonPath('data.items.0.receiptId', 'REC-1001')
        ->assertJsonPath('data.items.0.currency', 'SYP');

    $this->assertSame(['items'], array_keys($response->json('data')));
}

public function test_index_maps_the_column_names_the_contract_uses(): void
{
    Sanctum::actingAs($this->user);

    $item = $this->getJson('/api/getRegistrationReceipts')->json('data.items.0');

    $this->assertSame(100000.0, $item['receivedAmount']);   // <- paid_amount_usd
    $this->assertSame(150000.0, $item['totalDue']);         // <- total_amount_usd
    $this->assertSame('2026-08-20', $item['dueDate']);      // <- next_due_date
    $this->assertSame('Pending', $item['status']);          // Title-cased from the enum
}

public function test_send_creates_a_pending_receipt_against_the_matched_enrolment(): void
{
    Sanctum::actingAs($this->user);

    $this->postJson('/api/sendRegistrationReceipt', [
        'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
        'receivedAmount' => 100000, 'totalAmountDue' => 150000,
        'dueDate' => '2026-08-20', 'notes' => 'Add notes for accountant...',
    ])->assertOk()
      ->assertJsonPath('message', 'Registration receipt sent successfully.')
      ->assertJsonPath('data.status', 'Pending');

    $this->assertDatabaseHas('registration_receipts', [
        'student_course_id' => $this->mayaEnrolment->id,
        'branch_id' => $this->branch->id,
        'paid_amount_usd' => 100000,
        'total_amount_usd' => 150000,
        'notes' => 'Add notes for accountant...',
    ]);
}

/** THE guard. Two students named the same: refuse, do not pick one. */
public function test_an_ambiguous_student_name_is_refused_and_writes_nothing(): void
{
    $this->makeSecondStudentNamed('Maya Abo Dehn');   // enrolled on English B1 too
    $before = RegistrationReceipt::count();

    Sanctum::actingAs($this->user);

    $this->postJson('/api/sendRegistrationReceipt', [
        'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
        'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
    ])->assertStatus(422);

    $this->assertSame($before, RegistrationReceipt::count());
}

public function test_an_unmatched_student_name_is_refused(): void
{
    $before = RegistrationReceipt::count();

    Sanctum::actingAs($this->user);

    $this->postJson('/api/sendRegistrationReceipt', [
        'studentName' => 'Nobody At All', 'course' => 'English B1',
        'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
    ])->assertStatus(422);

    $this->assertSame($before, RegistrationReceipt::count());
}

public function test_an_unmatched_course_name_is_refused(): void
{
    $before = RegistrationReceipt::count();

    Sanctum::actingAs($this->user);

    $this->postJson('/api/sendRegistrationReceipt', [
        'studentName' => 'Maya Abo Dehn', 'course' => 'Klingon C3',
        'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
    ])->assertStatus(422);

    $this->assertSame($before, RegistrationReceipt::count());
}

/** A student at another branch is not "found" here, even by an exact name match. */
public function test_a_student_from_another_branch_is_not_matched(): void
{
    Sanctum::actingAs($this->user);

    $this->postJson('/api/sendRegistrationReceipt', [
        'studentName' => 'Omar Khalil', 'course' => 'Spanish A1',   // enrolled at otherBranch
        'receivedAmount' => 50000, 'totalAmountDue' => 120000, 'dueDate' => '2026-08-25',
    ])->assertStatus(422);
}

public function test_a_withdrawn_enrolment_is_not_matched(): void
{
    $this->mayaEnrolment->update(['withdrawn_at' => now()]);

    Sanctum::actingAs($this->user);

    $this->postJson('/api/sendRegistrationReceipt', [
        'studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
        'receivedAmount' => 100000, 'totalAmountDue' => 150000, 'dueDate' => '2026-08-20',
    ])->assertStatus(422);
}

public function test_the_generated_code_is_unique_across_two_sends(): void
{
    Sanctum::actingAs($this->user);

    $body = ['studentName' => 'Maya Abo Dehn', 'course' => 'English B1',
        'receivedAmount' => 10, 'totalAmountDue' => 20, 'dueDate' => '2026-08-20'];

    $first = $this->postJson('/api/sendRegistrationReceipt', $body)->json('data.receiptId');
    $second = $this->postJson('/api/sendRegistrationReceipt', $body)->json('data.receiptId');

    $this->assertNotSame($first, $second);
}
```

- [ ] **Step 2: Run to verify they fail; then implement**

The matcher, which is the whole point of this task:

```php
/**
 * Resolve the contract's name pair to exactly one live enrolment.
 *
 * The contract addresses the student and the course BY NAME, not by id (spec §5.5).
 * Names are not unique, so this refuses anything it cannot resolve to exactly one row.
 * Taking the first match would book a payment against the wrong student, which is the
 * worst thing this endpoint could do and is silent when it happens.
 *
 * Scoped to the caller's branch and to live enrolments: a withdrawn enrolment is not
 * something a new registration receipt can be raised against.
 */
private function matchEnrolment(int $branchId, string $studentName, string $courseName): StudentCourse
{
    $matches = StudentCourse::query()
        ->where('student_course.branch_id', $branchId)
        ->whereNull('student_course.withdrawn_at')
        ->whereHas('course', fn ($q) => $q->where('course_name', $courseName))
        ->whereHas('student.user', function ($q) use ($studentName) {
            // Concatenation differs between engines: MySQL has CONCAT_WS, SQLite has ||.
            // Comparing in PHP keeps one codepath and the row counts here are small.
            $q->whereNotNull('first_name');
        })
        ->with(['student.user', 'course'])
        ->get()
        ->filter(function (StudentCourse $enrolment) use ($studentName) {
            $user = $enrolment->student?->user;

            if ($user === null) {
                return false;
            }

            $full = implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name]));

            return mb_strtolower(trim($full)) === mb_strtolower(trim($studentName));
        })
        ->values();

    if ($matches->count() === 1) {
        return $matches->first();
    }

    throw ValidationException::withMessages([
        'studentName' => $matches->isEmpty()
            ? "No live enrolment found for \"{$studentName}\" on \"{$courseName}\" at this branch."
            : "\"{$studentName}\" matches {$matches->count()} enrolments on \"{$courseName}\". "
                .'Raise the receipt from the student record instead so the right one is used.',
    ]);
}
```

The name comparison is done in PHP deliberately — `CONCAT_WS` is MySQL-only and the SQLite `||` operator would need a second codepath, which is exactly the sort of divergence the CI constraint exists to prevent.

`code` generation: create the row, then set `code = 'REC-'.$row->id` and save, inside one transaction. Deriving it from the id is why the uniqueness test above passes without a counter.

- [ ] **Step 3: Register routes, run tests on both engines, commit**

```php
// Registration receipts (spec §5.5). The accountant COLLECTS on these
// (POST /accountant/registration/receipts/{id}/collect); this is the missing SEND side.
// The student and course arrive as NAMES — an ambiguous match is a 422, never a guess.
Route::get('/getRegistrationReceipts', [AdminReceiptController::class, 'index']);
Route::post('/sendRegistrationReceipt', [AdminReceiptController::class, 'send']);
```

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin/AdminReceiptEndpointsTest.php
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test tests/Feature/Admin/AdminReceiptEndpointsTest.php
./vendor/bin/pint app/Http/Controllers/Api/Admin app/Services/Admin app/Http/Resources/Admin app/Http/Requests/Admin app/Interfaces/Admin
git add app routes/admin.php tests/Feature/Admin/AdminReceiptEndpointsTest.php
git commit -m "feat(admin): the registration receipt send side, with strict name matching (Finanace, task 9)"
```

---

### Task 10: Decorators

**Files:**
- Create: `app/Decorators/Admin/AdminPayrollService/LoggedAdminPayrollService.php`
- Create: `app/Decorators/Admin/CashboxService/LoggedCashboxService.php`
- Create: `app/Decorators/Admin/ReportsService/{Logged,Cached}ReportsService.php`
- Create: `app/Decorators/Admin/ScheduleService/{Logged,Cached}ScheduleService.php`
- Create: `app/Decorators/Admin/AdminReceiptService/LoggedAdminReceiptService.php`
- Create: `app/Decorators/Admin/BonusService/LoggedBonusService.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Admin/AdminCacheInvalidationTest.php`

**Interfaces:**
- Consumes: all six interfaces from Tasks 3–9.
- Produces: nothing new. Every decorator implements the interface it wraps and changes no signature.

Read spec §4.5 before starting. **Never edit a base service to add caching or logging — that is what these are for.**

Cached methods and their keys, from spec §4.5:

| Method | Key | Invalidated by |
|---|---|---|
| `ReportsService::overview` | `admin_reports_overview_{branchId}` | nothing (TTL only) |
| `ReportsService::financial` | `admin_financial_reports_{branchId}_page_{p}_{perPage}` | nothing |
| `ReportsService::inventory` | `admin_inventory_reports_{branchId}_{filter}_page_{p}_{perPage}` | nothing |
| `ReportsService::announcements` | `admin_announcements_v{n}_{branchId}` | store/update/delete Announcement |
| `ScheduleService::holidays` | `admin_holidays_v{n}_{branchId}_page_{p}_{perPage}` | storeHoliday |

Everything else passes straight through the Cached decorator untouched. **`complaints` and `resolveComplaint` are NOT cached** even though they live on `ReportsService` — a complaint queue that lags an hour is a support failure.

- [ ] **Step 1: Write the failing invalidation tests**

```php
public function test_the_announcement_list_is_cached(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

    // Written behind the service's back — a cached read must not see it.
    Announcement::create(['branch_id' => $this->branch->id, 'admin_id' => $this->user->id,
        'title' => 'Snuck in', 'description' => 'x']);

    $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');
}

public function test_adding_an_announcement_through_the_endpoint_orphans_the_cache(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

    $this->postJson('/api/addAnnouncement', [
        'title' => 'Proper', 'date' => '2026-05-05', 'status' => 'Active', 'content' => 'x',
    ])->assertOk();

    $this->getJson('/api/getAnnouncements')->assertJsonCount(2, 'data.items');
}

public function test_deleting_an_announcement_orphans_the_cache(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

    $this->deleteJson("/api/deleteAnnouncement/{$this->announcement->id}")->assertOk();

    $this->getJson('/api/getAnnouncements')->assertJsonCount(0, 'data.items');
}

public function test_adding_a_holiday_orphans_the_holiday_cache(): void
{
    Sanctum::actingAs($this->user);

    $this->getJson('/api/getHolidays')->assertJsonCount(1, 'data.items');

    $this->postJson('/api/addHoliday', [
        'date' => '2026-12-25', 'holidayName' => 'Christmas',
    ])->assertOk();

    $this->getJson('/api/getHolidays')->assertJsonCount(2, 'data.items');
}

/** One branch's invalidation must not serve another branch's cached page. */
public function test_the_cache_key_carries_the_branch(): void
{
    Sanctum::actingAs($this->user);
    $this->getJson('/api/getAnnouncements')->assertJsonCount(1, 'data.items');

    Sanctum::actingAs($this->otherUser);
    $this->getJson('/api/getAnnouncements')->assertJsonCount(0, 'data.items');
}

/** The complaint queue must NOT be cached. */
public function test_complaints_are_not_cached(): void
{
    Sanctum::actingAs($this->user);
    $this->getJson('/api/getComplaints')->assertJsonCount(1, 'data.items');

    Complaint::create([
        'branch_id' => $this->branch->id,
        'complainant_id' => $this->user->id,
        'accused_id' => $this->otherUser->id,
        'title' => 'Audio issue',
        'description' => 'The speakers cut out mid-session.',
        'priority' => 'medium',
        'status' => 'pending',
    ]);

    $this->getJson('/api/getComplaints')->assertJsonCount(2, 'data.items');
}
```

These require a real cache driver. Confirm `phpunit.xml` does not force `CACHE_DRIVER=array` in a way that makes `Cache::remember` a no-op; if it does, set the driver explicitly in `setUp()` so the test actually exercises the decorator.

- [ ] **Step 2: Run to verify they fail; then write the decorators**

`CachedReportsService`, showing the version-counter shape the project uses:

```php
public function announcements(int $branchId): Collection
{
    $version = Cache::get("admin_announcements_version_{$branchId}", 1);

    return Cache::remember("admin_announcements_v{$version}_{$branchId}", 3600,
        fn () => $this->innerService->announcements($branchId));
}

public function storeAnnouncement(int $branchId, int $adminUserId, array $data): Announcement
{
    $announcement = $this->innerService->storeAnnouncement($branchId, $adminUserId, $data);

    $this->bumpAnnouncements($branchId);

    return $announcement;
}

/**
 * Orphans every cached announcement page for this branch at once by moving the version
 * the key is built from. `add` before `increment`: increment on a missing key is a
 * no-op in Redis, so a first-ever write would not invalidate anything.
 *
 * Inside afterCommit so a rolled-back write never invalidates a still-correct cache.
 * Note afterCommit DOES fire under RefreshDatabase, which is why the tests above work.
 */
private function bumpAnnouncements(int $branchId): void
{
    DB::afterCommit(function () use ($branchId) {
        $key = "admin_announcements_version_{$branchId}";
        Cache::add($key, 1, 3600);
        Cache::increment($key);
    });
}
```

Every uncached method on a Cached decorator is a straight pass-through:

```php
public function complaints(int $branchId, int $perPage = 10): LengthAwarePaginator
{
    // Deliberately not cached: a complaint queue an hour out of date is a support failure.
    return $this->innerService->complaints($branchId, $perPage);
}
```

The `Logged` decorators write one `Log::info` per write method with the acting branch and the affected id. Do not log request bodies — they carry money figures and names.

- [ ] **Step 3: Rewire the bindings**

In `AppServiceProvider::register()`, replace the six direct bindings from Tasks 3–9:

```php
$this->app->bind(ReportsServiceInterface::class, function ($app) {
    return new LoggedReportsService(
        new CachedReportsService($app->make(ReportsService::class))
    );
});

$this->app->bind(ScheduleServiceInterface::class, function ($app) {
    return new LoggedScheduleService(
        new CachedScheduleService($app->make(ScheduleService::class))
    );
});

// The remaining four are Logged only — no cache layer (spec §4.5).
$this->app->bind(AdminPayrollServiceInterface::class, fn ($app) => new LoggedAdminPayrollService($app->make(AdminPayrollService::class)));
$this->app->bind(CashboxServiceInterface::class, fn ($app) => new LoggedCashboxService($app->make(CashboxService::class)));
$this->app->bind(AdminReceiptServiceInterface::class, fn ($app) => new LoggedAdminReceiptService($app->make(AdminReceiptService::class)));
$this->app->bind(BonusServiceInterface::class, fn ($app) => new LoggedBonusService($app->make(BonusService::class)));
```

- [ ] **Step 4: Run the full Admin suite**

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test tests/Feature/Admin
```

Expected: PASS. A decorator that drops a method or changes a signature surfaces here as a resolution error, which is why the whole folder runs rather than just the new file.

- [ ] **Step 5: Commit**

```bash
./vendor/bin/pint app/Decorators/Admin app/Providers/AppServiceProvider.php
git add app tests/Feature/Admin/AdminCacheInvalidationTest.php
git commit -m "feat(admin): decorator chains, caching the five stable reads (Finanace, task 10)"
```

---

### Task 11: Coverage, Postman collection, and final verification

**Files:**
- Create: `tests/Feature/Admin/AdminRouteCoverageTest.php`
- Modify: `docs/postman/generate-accountant-collection.php` (or add an Admin sibling)
- Modify: `docs/superpowers/specs/2026-08-17-admin-finance-contract-design.md` (§8, if anything new surfaced)
- Modify: `CLAUDE.md`

**Interfaces:**
- Consumes: every route from Tasks 3–9.
- Produces: nothing consumed by later tasks. This is the closing task.

- [ ] **Step 1: Write the route coverage test**

`tests/Feature/Admin/AdminRouteCoverageTest.php`, in the shape of `AccountantRouteCoverageTest`. Pin all 27 URIs by name so a later refactor cannot silently drop one:

```php
private const FINANACE_ROUTES = [
    'GET|api/getPayroll',
    'GET|api/getPayrollDetails/{teacherId}',
    'POST|api/approvePayrollReport/{reportId}',
    'POST|api/confirmPayrollFund/{reportId}',
    'GET|api/getCashbox',
    'POST|api/addTransaction',
    'POST|api/cashbox/handover',
    'GET|api/finance/accountant-cashbox',
    'GET|api/getReportsOverview',
    'GET|api/getFinancialReports',
    'GET|api/getInventoryReports',
    'GET|api/getComplaints',
    'PATCH|api/resolveComplaint/{id}',
    'GET|api/getAnnouncements',
    'POST|api/addAnnouncement',
    'PUT|api/editAnnouncement/{id}',
    'DELETE|api/deleteAnnouncement/{id}',
    'GET|api/getScheduleSessions',
    'GET|api/getAppointments',
    'GET|api/getHolidays',
    'POST|api/addHoliday',
    'GET|api/getRegistrationReceipts',
    'POST|api/sendRegistrationReceipt',
    'GET|api/getBonuses',
    'POST|api/addBonus',
    'PUT|api/editBonus/{id}',
    'DELETE|api/deleteBonus/{id}',
];

public function test_every_finanace_route_is_registered(): void
{
    $registered = collect(Route::getRoutes())
        ->flatMap(fn ($r) => array_map(fn ($m) => $m.'|'.$r->uri(), $r->methods()))
        ->all();

    foreach (self::FINANACE_ROUTES as $route) {
        $this->assertContains($route, $registered, "missing route: {$route}");
    }
}

public function test_there_are_twenty_seven_of_them(): void
{
    $this->assertCount(27, self::FINANACE_ROUTES);
}

public function test_every_finanace_route_is_behind_sanctum(): void
{
    foreach (self::FINANACE_ROUTES as $route) {
        [$method, $uri] = explode('|', $route);

        $registered = collect(Route::getRoutes())
            ->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));

        $this->assertContains('auth:sanctum', $registered->gatherMiddleware(),
            "{$route} is not behind auth:sanctum");
    }
}

public function test_every_service_is_resolvable(): void
{
    foreach ([
        AdminPayrollServiceInterface::class, CashboxServiceInterface::class,
        ReportsServiceInterface::class, ScheduleServiceInterface::class,
        AdminReceiptServiceInterface::class, BonusServiceInterface::class,
    ] as $interface) {
        $this->assertNotNull(app($interface), "{$interface} does not resolve");
    }
}
```

The last test is the one that catches the classic failure: a service written but never registered in `AppServiceProvider`.

- [ ] **Step 2: Run the whole suite on both engines**

```bash
docker compose restart laravel.test && docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test
docker compose exec -T -e DB_CONNECTION=sqlite laravel.test php artisan test --exclude-group=future
```

Expected: all green, except the two pre-existing failures from the owner's uncommitted `middle_name` migration change. **Confirm they are the same two and are not caused by this work** — if the count changed, find out why before committing.

- [ ] **Step 3: Regenerate the Postman collection**

The generator writes a file the container reads. **Redirecting into the collection truncates it on the host before the container opens it** — this bit once already. Two steps:

```bash
docker compose exec -T laravel.test php docs/postman/generate-admin-collection.php > /tmp/admin-collection.json
cp /tmp/admin-collection.json docs/postman/admin-collection.json
```

Verify every request landed in a real folder — grouping by URI prefix puts flat URLs like `getPayroll` in `Ungrouped`, which is how 26 requests were misfiled once before:

```bash
php -r '$c=json_decode(file_get_contents("docs/postman/admin-collection.json"),true); foreach($c["item"] as $f){ echo $f["name"].": ".count($f["item"] ?? [])."\n"; }'
```

Expected: six folders matching the contract's — Payroll 4, Cashbox 4, Reports 9, Schedule 4, Receipts 2, Bonuses 4. **`Ungrouped: 0` or no such folder.**

- [ ] **Step 4: Update CLAUDE.md**

Add to the Architecture section, since the route split changes where a reader looks first:

```markdown
### Routes

`routes/api.php` holds only the public routes, the JMeter dump and the disabled payroll
block. Each role's routes live in its own file — `routes/admin.php`, `accountant.php`,
`student.php`, `secretary.php` — all loaded by `RouteServiceProvider` under the same
`api` middleware and `/api` prefix, **with no prefix of their own**, so the URLs are
unchanged from when they all shared one file. A new route goes in its role's file.
```

Also correct the Payroll section: it currently says no enum class exists for payroll status, which is still true of `teacher_payrolls.status`, but `payroll_periods` uses `PayrollApprovalStatus`. Make that distinction explicit.

- [ ] **Step 5: Update the spec's open items**

Anything discovered during implementation goes into spec §8 — particularly if the handover shape (§8 item 2) or the `getRegistrationReceipts` pagination question (§8 item 7) got resolved by talking to the frontend team.

- [ ] **Step 6: Commit and push**

```bash
git add tests/Feature/Admin/AdminRouteCoverageTest.php docs CLAUDE.md
git commit -m "test(admin): pin the 27-route Finanace surface and regenerate the collection (Finanace, task 11)"
git push
```

---

## Verification checklist

Run before declaring the phase done:

- [ ] `php artisan route:list` diffed against the Task 2 baseline shows **only the 27 additions** — no URL changed.
- [ ] Full suite green on MySQL **and** SQLite, minus the two pre-existing `middle_name` failures.
- [ ] `AccountantRouteCoverageTest` Secretary guards pass, and were mutation-tested in Task 2 Step 8.
- [ ] `git diff <baseline> --stat -- '*ecretary*'` shows content changes of **zero lines** (a rename is expected; an edit is not).
- [ ] Every one of the six interfaces resolves from the container.
- [ ] The Postman collection has six folders and no `Ungrouped`.
- [ ] The ERD shows 82 tables and both Task 1 changes.

## Known open items carried into the next phase

These are recorded in spec §8 and are **not** bugs in this work — they are decisions nobody has made:

1. **The payroll ladder is not role-gated.** `approvePayrollReport` and `confirmPayrollFund` accept any authenticated user with a branch. This is the headline item for the permissions phase.
2. `POST /cashbox/handover` has no contract; its direction, body and response are inferred.
3. `getAppointments.type` is hardcoded `"Interview"` — `manager_appointments` has no type column.
4. Bonuses granted after a payroll row is generated do not retro-apply to it.
5. A language with no `language_session_durations` row contributes 0 hours. Seeding every language is an operational prerequisite.
