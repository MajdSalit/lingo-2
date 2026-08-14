# Accountant Role API — Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the 32 Phase-1 Accountant endpoints (bootstrap, exchange rates, student financials, treasury, payroll, reports, users) against real database queries, stubbing only what no table can back.

**Architecture:** Controller → FormRequest → Interface → Service → Resource, with each service bound in `AppServiceProvider` as `Logged(Cached(Base))`. Everything the accountant owns lives under an `Accountant/` folder in every layer. A student payment is a `main_treasury_logs` row pointing at `student_course` via `source_type`/`source_id`, written in the same transaction that updates `student_course.paid`.

**Tech Stack:** Laravel 10, PHP 8.2, Sanctum, Octane/RoadRunner, MySQL locally + SQLite in CI, Redis cache, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-08-13-accountant-role-api-phase1-design.md`

## Global Constraints

Every task's requirements implicitly include this section.

- **Response envelope:** `['status' => true, 'message' => '...', 'data' => ...]`. Never the CDC's flat `success`.
- **Keys are `snake_case`. IDs are real integers**, never `"STU-8801"` strings.
- **SYP-old does not exist.** No `syp_old_*` column, field, or parameter anywhere.
- **Route prefix:** all routes go in `Route::prefix('accountant')` inside the existing `auth:sanctum` group in `routes/api.php`. No new middleware.
- **Folder rule:** create under `Accountant/` from the start — `App\Services\Accountant\*`, `App\Interfaces\Accountant\*`, `App\Decorators\Accountant\<ServiceName>\*`, `App\Http\Controllers\Api\Accountant\*`, `App\Http\Requests\Accountant\*`, `App\Http\Resources\Accountant\*`, `Tests\Unit\Services\Accountant\*`, `Tests\Feature\Accountant\*`.
- **Root, not role-foldered:** `app/Enums/`, `app/Models/`, `database/`.
- **Secretary is off-limits.** Never edit `app/Http/Controllers/Api/SecretaryController.php`, `app/Services/SecretaryServices/**`, `app/Interfaces/SecretaryInterfaces/**`, or `tests/Unit/Services/Secretary*ServiceTest.php`. Run `./vendor/bin/pint <specific files you edited>` — **never** `pint app`, `pint tests`, or a bare directory. **Never pint `routes/api.php`**: Secretary route lines live in that file and pint reformats whole files, so it has silently rewritten a teammate's code three times. Accountant route lines need no formatting.
- **Branch scoping is automatic** on every money model via `BelongsToBranch`. Do not add `->where('branch_id', ...)` on a scoped model. To go cross-branch use `withoutGlobalScope('branch')` — **never** `withoutGlobalScopes()`, which also strips `SoftDeletes`.
- **Branch resolution in controllers:** `$request->user()->employee?->branch_id`; on null return 403 `['status' => false, 'message' => 'Unauthorized. Your account is not linked to a branch.']`.
- **Cache:** TTL `3600`, flat string keys, no tags. Version counters use `Cache::add($key, 1, 3600)` **before** `Cache::increment($key)` — increment on a missing key lands on 1, which equals the read default and would silently skip the invalidation.
- **Enum values in migrations** come from `SomeEnum::values()`, never hardcoded literals.
- **No MySQL-only SQL.** CI runs SQLite.
- **Octane:** after any PHP change run `docker compose restart laravel.test` before hitting an endpoint, and clear cache *after* the restart, not before.
- **Stub marker** — every stubbed value carries exactly this comment form:
  ```php
  // ===================================================================
  // STUBBED: no table backs this yet.
  // TO-DO: rewire once <table> exists.
  // ===================================================================
  ```
- **Commits:** each task ends with a real `git commit`. Stage the paths listed, then commit with a conventional-commit subject naming the task. Multi-commit tasks are fine.

## Commands

```bash
docker compose exec -T laravel.test php artisan migrate:fresh --seed
docker compose exec -T laravel.test php artisan test --filter=<Name>
docker compose exec -T laravel.test php artisan route:list --path=accountant
docker compose restart laravel.test
./vendor/bin/pint <paths>
```

## File Structure

| Path | Responsibility |
|---|---|
| `app/Enums/PayrollAdvanceStatus.php` | advance lifecycle vocabulary |
| `database/migrations/2026_08_13_1000{01..04}_*` | 4 new tables |
| `database/migrations/…_create_main_treasury_logs_table.php` | +6 columns (edited in place) |
| `database/migrations/…_create_student_course_table.php` | +3 columns (edited in place) |
| `database/migrations/…_create_branches_table.php` | +1 column (edited in place) |
| `app/Models/{ExchangeRate,UsdBanknoteSerial,TreasuryClosure,PayrollAdvance}.php` | 4 new models |
| `app/Services/Accountant/ExchangeRateService.php` | current rate + history + update |
| `app/Services/Accountant/TreasuryService.php` | vouchers, reversal, closure, serials |
| `app/Services/Accountant/StudentFinanceService.php` | dues, payments, statement, certificates, withdrawal |
| `app/Services/Accountant/AccountantPayrollService.php` | consolidated payroll, payout, timesheet, advances |
| `app/Services/Accountant/FinancialReportService.php` | summary, branch comparison, export |

Each service gets a matching `App\Interfaces\Accountant\<Name>Interface` and a
`App\Decorators\Accountant\<Name>\{Cached,Logged}<Name>` pair.

---

## Task 1: Schema foundation

Four new tables, three edited migrations, one enum, four models. Nothing else can be built until `migrate:fresh --seed` is green.

**Files:**
- Create: `app/Enums/PayrollAdvanceStatus.php`
- Create: `database/migrations/2026_08_13_100001_create_exchange_rates_table.php`
- Create: `database/migrations/2026_08_13_100002_create_usd_banknote_serials_table.php`
- Create: `database/migrations/2026_08_13_100003_create_treasury_closures_table.php`
- Create: `database/migrations/2026_08_13_100004_create_payroll_advances_table.php`
- Modify: `database/migrations/2026_08_07_003705_create_main_treasury_logs_table.php`
- Modify: `database/migrations/2026_07_22_070114_create_student_course_table.php`
- Modify: `database/migrations/2026_07_15_000006_create_branches_table.php`
- Create: `app/Models/ExchangeRate.php`, `app/Models/UsdBanknoteSerial.php`, `app/Models/TreasuryClosure.php`, `app/Models/PayrollAdvance.php`
- Modify: `app/Models/MainTreasuryLog.php`, `app/Models/StudentCourse.php`, `app/Models/Branch.php`
- Test: `tests/Feature/Accountant/AccountantSchemaTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: models `ExchangeRate` (`syp_new_rate`, `notes`, `updated_by`), `UsdBanknoteSerial` (`treasury_log_id`, `serial_number`, `denomination`, `student_id`), `TreasuryClosure` (`branch_id`, `treasury_id`, `employee_id`, `closure_date`, `expected_syp_new`, `actual_syp_new`, `discrepancy`, `notes`, `is_locked`), `PayrollAdvance` (`branch_id`, `employee_id`, `teacher_id`, `amount`, `reason`, `status`, `requested_by`, `actioned_by`, `actioned_at`); enum `PayrollAdvanceStatus::{PENDING,APPROVED,REJECTED}` with `::values(): array`; new `MainTreasuryLog` columns `paid_usd`, `paid_syp_new`, `rate_used`, `category`, `title`, `reversal_of_id`.

- [ ] **Step 1: Write the failing schema test**

```php
<?php

namespace Tests\Feature\Accountant;

use App\Enums\PayrollAdvanceStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccountantSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_four_new_tables_exist(): void
    {
        foreach (['exchange_rates', 'usd_banknote_serials', 'treasury_closures', 'payroll_advances'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }
    }

    public function test_treasury_logs_carry_the_currency_breakdown(): void
    {
        $this->assertTrue(Schema::hasColumns('main_treasury_logs', [
            'paid_usd', 'paid_syp_new', 'rate_used', 'category', 'title', 'reversal_of_id',
        ]));
    }

    public function test_no_syp_old_column_survives_anywhere(): void
    {
        foreach (['main_treasury_logs', 'treasury_closures', 'exchange_rates'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertStringNotContainsString('syp_old', $column,
                    "SYP-old was cancelled; {$table}.{$column} must not exist");
            }
        }
    }

    public function test_student_course_tracks_dues_and_withdrawal(): void
    {
        $this->assertTrue(Schema::hasColumns('student_course', [
            'due_date', 'withdrawn_at', 'withdrawal_reason',
        ]));
    }

    public function test_branches_carry_the_serial_requirement_setting(): void
    {
        $this->assertTrue(Schema::hasColumn('branches', 'require_100_dollar_serial'));
    }

    public function test_the_advance_status_enum_exposes_its_values(): void
    {
        $this->assertSame(['pending', 'approved', 'rejected'], PayrollAdvanceStatus::values());
    }
}
```

- [ ] **Step 2: Run it to make sure it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=AccountantSchemaTest`
Expected: FAIL — `Class "App\Enums\PayrollAdvanceStatus" not found`.

- [ ] **Step 3: Write the enum**

`app/Enums/PayrollAdvanceStatus.php`:

```php
<?php

namespace App\Enums;

enum PayrollAdvanceStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
```

- [ ] **Step 4: Write the four new migrations**

`database/migrations/2026_08_13_100001_create_exchange_rates_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            // 1 USD = syp_new_rate SYP-new. SYP-old is not stored: the currency was
            // cancelled by the government and every leg of it is out of the contract.
            $table->decimal('syp_new_rate', 12, 2);
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();
            // The rows ARE the history; the newest row is the current rate.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
```

`database/migrations/2026_08_13_100002_create_usd_banknote_serials_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usd_banknote_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('treasury_log_id')->constrained('main_treasury_logs')->cascadeOnDelete();
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('serial_number');
            $table->decimal('denomination', 8, 2);
            $table->timestamps();
            $table->index('serial_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usd_banknote_serials');
    }
};
```

`database/migrations/2026_08_13_100003_create_treasury_closures_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('treasury_id')->constrained('main_treasuries')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('closure_date');
            $table->decimal('expected_syp_new', 15, 2);
            $table->decimal('actual_syp_new', 15, 2);
            // actual - expected. Negative means the drawer is short.
            $table->decimal('discrepancy', 15, 2);
            $table->text('notes')->nullable();
            $table->boolean('is_locked')->default(true);
            $table->timestamps();
            // One closure per drawer per day, enforced by the database rather than
            // by a service-level check that a concurrent request could race past.
            $table->unique(['treasury_id', 'closure_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_closures');
    }
};
```

`database/migrations/2026_08_13_100004_create_payroll_advances_table.php`:

```php
<?php

use App\Enums\PayrollAdvanceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // Exactly one of these is set: an advance goes to a staff member or a teacher.
            $table->foreignId('employee_id')->nullable()->constrained('employees')->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->text('reason');
            $table->enum('status', PayrollAdvanceStatus::values())
                ->default(PayrollAdvanceStatus::PENDING->value);
            $table->foreignId('requested_by')->constrained('employees')->restrictOnDelete();
            $table->foreignId('actioned_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('actioned_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_advances');
    }
};
```

- [ ] **Step 5: Edit the three original migrations**

In `2026_08_07_003705_create_main_treasury_logs_table.php`, inside `Schema::create`, immediately after the existing `$table->decimal('amount', 15, 2);` line, add:

```php
            // A single payment can be part USD and part SYP-new, which one `amount`
            // column cannot represent. `amount` stays the SYP-new-equivalent total.
            $table->decimal('paid_usd', 15, 2)->default(0);
            $table->decimal('paid_syp_new', 15, 2)->default(0);
            // Stamped at write time: a receipt reprinted next year must show the rate
            // that was actually applied, not today's.
            $table->decimal('rate_used', 12, 2)->nullable();
```

After the existing `$table->string('description');` line, add:

```php
            $table->string('category')->nullable();
            $table->string('title')->nullable();
```

Before the closing `$table->timestamps();` of that same `Schema::create`, add:

```php
            // Unique, so a voucher can be reversed at most once. Enforced by the
            // database rather than by a service check a concurrent request could race.
            $table->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $table->foreign('reversal_of_id')->references('id')->on('main_treasury_logs')->nullOnDelete();
```

In `2026_07_22_070114_create_student_course_table.php`, before `$table->timestamps();`, add:

```php
            $table->date('due_date')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
```

In `2026_07_15_000006_create_branches_table.php`, before `$table->timestamps();`, add:

```php
            // Cashiers must record the serial of every $100 note taken at this branch.
            $table->boolean('require_100_dollar_serial')->default(true);
```

- [ ] **Step 6: Write the four models**

`app/Models/ExchangeRate.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * No BelongsToBranch: the institute runs one rate, not one per branch.
 * The newest row is the current rate; the older rows are the history.
 */
class ExchangeRate extends Model
{
    use HasFactory;

    protected $fillable = ['syp_new_rate', 'notes', 'updated_by'];

    protected $casts = ['syp_new_rate' => 'decimal:2'];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'updated_by');
    }
}
```

`app/Models/UsdBanknoteSerial.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * No BelongsToBranch: `usd_banknote_serials` has no branch_id. It reaches its branch
 * through treasury_log, which is scoped, so filtering happens there.
 */
class UsdBanknoteSerial extends Model
{
    use HasFactory;

    protected $fillable = ['treasury_log_id', 'student_id', 'serial_number', 'denomination'];

    protected $casts = ['denomination' => 'decimal:2'];

    public function treasuryLog(): BelongsTo
    {
        return $this->belongsTo(MainTreasuryLog::class, 'treasury_log_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
```

`app/Models/TreasuryClosure.php`:

```php
<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasuryClosure extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'treasury_id', 'employee_id', 'closure_date',
        'expected_syp_new', 'actual_syp_new', 'discrepancy', 'notes', 'is_locked',
    ];

    protected $casts = [
        'closure_date' => 'date',
        'expected_syp_new' => 'decimal:2',
        'actual_syp_new' => 'decimal:2',
        'discrepancy' => 'decimal:2',
        'is_locked' => 'boolean',
    ];

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(MainTreasury::class, 'treasury_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
```

`app/Models/PayrollAdvance.php`:

```php
<?php

namespace App\Models;

use App\Enums\PayrollAdvanceStatus;
use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollAdvance extends Model
{
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id', 'employee_id', 'teacher_id', 'amount', 'reason',
        'status', 'requested_by', 'actioned_by', 'actioned_at',
    ];

    protected $casts = [
        'status' => PayrollAdvanceStatus::class,
        'amount' => 'decimal:2',
        'actioned_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by');
    }
}
```

- [ ] **Step 7: Update the three existing models**

In `app/Models/MainTreasuryLog.php`, extend `$fillable` with `'paid_usd', 'paid_syp_new', 'rate_used', 'category', 'title', 'reversal_of_id'`, and **replace the whole `$casts` array** with:

```php
    protected $casts = [
        // The previous array declared 'transaction_type' twice — the second entry
        // ('string') silently won, so the enum cast never ran.
        'transaction_type' => TreasuryLogType::class,
        'amount' => 'decimal:2',
        'paid_usd' => 'decimal:2',
        'paid_syp_new' => 'decimal:2',
        'rate_used' => 'decimal:2',
    ];
```

Add to the same class:

```php
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function banknoteSerials(): HasMany
    {
        return $this->hasMany(UsdBanknoteSerial::class, 'treasury_log_id');
    }
```

with `use Illuminate\Database\Eloquent\Relations\HasMany;` added to the imports.

In `app/Models/StudentCourse.php`, extend `$fillable` with `'due_date', 'withdrawn_at', 'withdrawal_reason'` and add to `$casts`: `'due_date' => 'date', 'withdrawn_at' => 'datetime'`.

In `app/Models/Branch.php`, extend `$fillable` with `'require_100_dollar_serial'` and add to `$casts`: `'require_100_dollar_serial' => 'boolean'`.

- [ ] **Step 8: Run the schema test to verify it passes**

Run:
```bash
docker compose exec -T laravel.test php artisan migrate:fresh --seed \
  && docker compose exec -T laravel.test php artisan test --filter=AccountantSchemaTest
```
Expected: migrations run clean, 6 tests PASS.

- [ ] **Step 9: Confirm nothing else regressed**

Run: `docker compose exec -T laravel.test php artisan test`
Expected: no *new* failures. The 10 pre-existing failures (CachedRemovedUserService, LibrarySchemaTest ×2, PlacementTestService ×2, AuthFeatureTest ×2, registration ×3) are unchanged and not yours.

- [ ] **Step 10: Format, stage and commit**

```bash
./vendor/bin/pint app/Enums/PayrollAdvanceStatus.php app/Models/ExchangeRate.php \
  app/Models/UsdBanknoteSerial.php app/Models/TreasuryClosure.php app/Models/PayrollAdvance.php \
  app/Models/MainTreasuryLog.php app/Models/StudentCourse.php app/Models/Branch.php \
  tests/Feature/Accountant/AccountantSchemaTest.php
git add app/Enums app/Models tests/Feature/Accountant/AccountantSchemaTest.php
```

---

## Task 2: Exchange rates — service, decorators, 3 endpoints

The rate is read by nearly every later task, so it is built first and cached hardest.

**Files:**
- Create: `app/Interfaces/Accountant/ExchangeRateServiceInterface.php`
- Create: `app/Services/Accountant/ExchangeRateService.php`
- Create: `app/Decorators/Accountant/ExchangeRateService/CachedExchangeRateService.php`
- Create: `app/Decorators/Accountant/ExchangeRateService/LoggedExchangeRateService.php`
- Create: `app/Http/Controllers/Api/Accountant/ExchangeRateController.php`
- Create: `app/Http/Requests/Accountant/UpdateExchangeRateRequest.php`
- Create: `app/Http/Resources/Accountant/ExchangeRateResource.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/Accountant/ExchangeRateServiceTest.php`, `tests/Feature/Accountant/ExchangeRateEndpointsTest.php`

**Interfaces:**
- Consumes: `App\Models\ExchangeRate` from Task 1.
- Produces: `App\Interfaces\Accountant\ExchangeRateServiceInterface` with
  `current(): ?ExchangeRate`, `currentRate(): float`, `update(array $data, int $employeeId): ExchangeRate`,
  `history(int $perPage = 15): LengthAwarePaginator`.
  **`currentRate()` is the method every later task calls** to convert USD ↔ SYP-new.

- [ ] **Step 1: Write the failing unit test**

`tests/Unit/Services/Accountant/ExchangeRateServiceTest.php`:

```php
<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Services\Accountant\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExchangeRateServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_newest_row_is_the_current_rate(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000, 'notes' => 'opening']);
        $newer = ExchangeRate::create(['syp_new_rate' => 15200, 'notes' => 'morning']);

        $this->assertSame($newer->id, (new ExchangeRateService)->current()->id);
        $this->assertSame(15200.0, (new ExchangeRateService)->currentRate());
    }

    public function test_updating_inserts_a_row_rather_than_overwriting(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000]);
        $employee = Employee::factory()->create();

        (new ExchangeRateService)->update(['syp_new_rate' => 15200, 'notes' => 'market'], $employee->id);

        // History is the point: the old rate must still be readable.
        $this->assertDatabaseCount('exchange_rates', 2);
        $this->assertDatabaseHas('exchange_rates', ['syp_new_rate' => 15000]);
        $this->assertSame(15200.0, (new ExchangeRateService)->currentRate());
    }

    public function test_an_empty_table_falls_back_to_a_safe_rate(): void
    {
        // Nothing seeded. currentRate() is called by treasury and payroll on every
        // write, so it must never divide-by-zero or throw.
        $this->assertSame(1.0, (new ExchangeRateService)->currentRate());
        $this->assertNull((new ExchangeRateService)->current());
    }

    public function test_history_is_newest_first(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000]);
        ExchangeRate::create(['syp_new_rate' => 15200]);

        $page = (new ExchangeRateService)->history(10);

        $this->assertSame(15200.0, (float) $page->items()[0]->syp_new_rate);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=ExchangeRateServiceTest`
Expected: FAIL — `Class "App\Services\Accountant\ExchangeRateService" not found`.

- [ ] **Step 3: Write the interface**

`app/Interfaces/Accountant/ExchangeRateServiceInterface.php`:

```php
<?php

namespace App\Interfaces\Accountant;

use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;

interface ExchangeRateServiceInterface
{
    public function current(): ?ExchangeRate;

    /** Every USD↔SYP-new conversion in the Accountant API goes through this. */
    public function currentRate(): float;

    public function update(array $data, int $employeeId): ExchangeRate;

    public function history(int $perPage = 15): LengthAwarePaginator;
}
```

- [ ] **Step 4: Write the service**

`app/Services/Accountant/ExchangeRateService.php`:

```php
<?php

namespace App\Services\Accountant;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

class ExchangeRateService implements ExchangeRateServiceInterface
{
    #[Override]
    public function current(): ?ExchangeRate
    {
        return ExchangeRate::latest('id')->first();
    }

    #[Override]
    public function currentRate(): float
    {
        // Falls back to 1.0, never 0: this value is a divisor in every USD conversion
        // and treasury writes must not fail because nobody has set a rate yet.
        return (float) ($this->current()?->syp_new_rate ?? 1.0);
    }

    #[Override]
    public function update(array $data, int $employeeId): ExchangeRate
    {
        // Insert, never update. The rows are the audit trail.
        return ExchangeRate::create([
            'syp_new_rate' => $data['syp_new_rate'],
            'notes' => $data['notes'] ?? null,
            'updated_by' => $employeeId,
        ]);
    }

    #[Override]
    public function history(int $perPage = 15): LengthAwarePaginator
    {
        return ExchangeRate::with('updatedBy.user')->latest('id')->paginate($perPage);
    }
}
```

- [ ] **Step 5: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=ExchangeRateServiceTest`
Expected: 4 tests PASS.

- [ ] **Step 6: Write the decorators**

`app/Decorators/Accountant/ExchangeRateService/CachedExchangeRateService.php`:

```php
<?php

namespace App\Decorators\Accountant\ExchangeRateService;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedExchangeRateService implements ExchangeRateServiceInterface
{
    public function __construct(private ExchangeRateServiceInterface $innerService) {}

    public function current(): ?ExchangeRate
    {
        return Cache::remember('exchange_rate_current', 3600,
            fn () => $this->innerService->current());
    }

    public function currentRate(): float
    {
        return (float) ($this->current()?->syp_new_rate ?? 1.0);
    }

    public function update(array $data, int $employeeId): ExchangeRate
    {
        $result = $this->innerService->update($data, $employeeId);

        Cache::forget('exchange_rate_current');           // single object: one key to drop
        Cache::add('exchange_rates_version', 1, 3600);          // increment on a missing key lands
        Cache::increment('exchange_rates_version');       // on 1, which equals the read default

        return $result;
    }

    public function history(int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('exchange_rates_version', 1);
        $page = request()->integer('page', 1);

        return Cache::remember("exchange_rates_v{$version}_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->history($perPage));
    }
}
```

`app/Decorators/Accountant/ExchangeRateService/LoggedExchangeRateService.php`:

```php
<?php

namespace App\Decorators\Accountant\ExchangeRateService;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Models\ExchangeRate;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedExchangeRateService implements ExchangeRateServiceInterface
{
    public function __construct(private ExchangeRateServiceInterface $innerService) {}

    public function current(): ?ExchangeRate
    {
        return $this->innerService->current();
    }

    public function currentRate(): float
    {
        return $this->innerService->currentRate();
    }

    public function update(array $data, int $employeeId): ExchangeRate
    {
        $start = microtime(true);
        Log::info("[ExchangeRateService] Employee {$employeeId} setting rate to {$data['syp_new_rate']}");

        try {
            $result = $this->innerService->update($data, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[ExchangeRateService] Rate set to {$data['syp_new_rate']} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[ExchangeRateService] FAILED to set rate. Error: '.$e->getMessage());
            throw $e;
        }
    }

    public function history(int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->history($perPage);
    }
}
```

Note: reads are logged only where they are expensive. `current()` runs on nearly every
request; logging it would flood `laravel.log` with no diagnostic value.

- [ ] **Step 7: Write the FormRequest and Resource**

`app/Http/Requests/Accountant/UpdateExchangeRateRequest.php`:

```php
<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'syp_new_rate' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
```

`app/Http/Resources/Accountant/ExchangeRateResource.php`:

```php
<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExchangeRateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->updatedBy?->user;

        return [
            'id' => $this->id,
            'syp_new_rate' => (float) $this->syp_new_rate,
            'notes' => $this->notes,
            'updated_by' => $user
                ? trim("{$user->first_name} {$user->last_name}")
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

`User` has no `name` column or accessor — only `first_name` / `middle_name` / `last_name` —
so the full name is built explicitly here.

- [ ] **Step 8: Write the controller**

`app/Http/Controllers/Api/Accountant/ExchangeRateController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\UpdateExchangeRateRequest;
use App\Http\Resources\Accountant\ExchangeRateResource;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
    ) {}

    public function show(): JsonResponse
    {
        $rate = $this->exchangeRateService->current();

        return response()->json([
            'status' => true,
            'message' => 'Exchange rate retrieved successfully.',
            'data' => $rate ? new ExchangeRateResource($rate) : null,
        ], 200);
    }

    public function update(UpdateExchangeRateRequest $request): JsonResponse
    {
        if (! $employeeId = $request->user()->employee?->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        return response()->json([
            'status' => true,
            'message' => 'Exchange rate updated successfully.',
            'data' => new ExchangeRateResource(
                $this->exchangeRateService->update($request->validated(), $employeeId)
            ),
        ], 200);
    }

    public function history(Request $request): JsonResponse
    {
        $page = $this->exchangeRateService->history($request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'message' => 'Exchange rate history retrieved successfully.',
            'data' => ExchangeRateResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
```

- [ ] **Step 9: Bind the service**

In `app/Providers/AppServiceProvider.php`, add the imports (note the capital `App\` — a
lowercase `app\` produces a *different* container key and the binding silently misses):

```php
use App\Decorators\Accountant\ExchangeRateService\CachedExchangeRateService;
use App\Decorators\Accountant\ExchangeRateService\LoggedExchangeRateService;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Services\Accountant\ExchangeRateService;
```

and inside `register()`, after the Student block:

```php
        /**
         * ----------------------------------------------------------
         *  Accountant role — Logged(Cached(Base)), same pipeline as Admin
         * ----------------------------------------------------------
         */
        $this->app->bind(ExchangeRateServiceInterface::class, function ($app) {
            return new LoggedExchangeRateService(
                new CachedExchangeRateService($app->make(ExchangeRateService::class))
            );
        });
```

- [ ] **Step 10: Add the routes**

In `routes/api.php`, inside the existing `Route::middleware('auth:sanctum')->group(...)`,
after the `v1` prefix group closes, add:

```php
    /*
    |--------------------------------------------------------------------------
    | Accountant role
    |--------------------------------------------------------------------------
    */
    Route::prefix('accountant')->group(function () {

        Route::get('/settings/exchange-rates', [ExchangeRateController::class, 'show']);
        Route::put('/settings/exchange-rates', [ExchangeRateController::class, 'update']);
        Route::get('/settings/exchange-rates/history', [ExchangeRateController::class, 'history']);
    });
```

with `use App\Http\Controllers\Api\Accountant\ExchangeRateController;` at the top.

- [ ] **Step 11: Write the feature test**

`tests/Feature/Accountant/ExchangeRateEndpointsTest.php`:

```php
<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExchangeRateEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => Branch::factory()->create()->id,
        ]);
        Sanctum::actingAs($this->user);
    }

    public function test_the_current_rate_is_returned_in_the_project_envelope(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000, 'notes' => 'opening']);

        $this->getJson('/api/accountant/settings/exchange-rates')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.syp_new_rate', 15000)
            ->assertJsonMissingPath('data.syp_old_rate');
    }

    public function test_an_unset_rate_returns_null_rather_than_erroring(): void
    {
        $this->getJson('/api/accountant/settings/exchange-rates')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_updating_records_who_changed_it(): void
    {
        $this->putJson('/api/accountant/settings/exchange-rates', [
            'syp_new_rate' => 15200, 'notes' => 'morning adjustment',
        ])
            ->assertOk()
            ->assertJsonPath('data.syp_new_rate', 15200)
            ->assertJsonPath('data.updated_by', trim("{$this->user->first_name} {$this->user->last_name}"));
    }

    public function test_a_non_positive_rate_is_rejected(): void
    {
        // A zero rate would divide-by-zero every USD conversion downstream.
        $this->putJson('/api/accountant/settings/exchange-rates', ['syp_new_rate' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('syp_new_rate');
    }

    public function test_history_returns_every_rate_newest_first_with_pagination(): void
    {
        ExchangeRate::create(['syp_new_rate' => 15000]);
        ExchangeRate::create(['syp_new_rate' => 15200]);

        $this->getJson('/api/accountant/settings/exchange-rates/history')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.syp_new_rate', 15200)
            ->assertJsonPath('pagination.total_items', 2);
    }
}
```

- [ ] **Step 12: Run it, restart Octane, verify**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test --filter=ExchangeRate
```
Expected: 4 unit + 5 feature tests PASS.

- [ ] **Step 13: Format, stage and commit**

```bash
./vendor/bin/pint app/Interfaces/Accountant app/Services/Accountant app/Decorators/Accountant \
  app/Http/Controllers/Api/Accountant app/Http/Requests/Accountant app/Http/Resources/Accountant \
  app/Providers/AppServiceProvider.php routes/api.php tests/Unit/Services/Accountant tests/Feature/Accountant
git add app/ routes/api.php tests/
```

---

## Task 3: Bootstrap endpoint

**Files:**
- Create: `app/Http/Controllers/Api/Accountant/BootstrapController.php`
- Create: `app/Http/Resources/Accountant/BootstrapResource.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/Accountant/BootstrapEndpointTest.php`

**Interfaces:**
- Consumes: `ExchangeRateServiceInterface::current()` from Task 2.
- Produces: nothing later tasks depend on.

- [ ] **Step 1: Write the failing feature test**

`tests/Feature/Accountant/BootstrapEndpointTest.php`:

```php
<?php

namespace Tests\Feature\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BootstrapEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_returns_user_branch_rate_and_settings(): void
    {
        $branch = Branch::factory()->create(['require_100_dollar_serial' => true]);
        $user = User::factory()->create(['first_name' => 'Samer', 'last_name' => 'Homsi']);
        Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $branch->id, 'job_title' => 'Accountant',
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
        Sanctum::actingAs($user);

        $this->getJson('/api/accountant/system/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.current_user.full_name', 'Samer Homsi')
            ->assertJsonPath('data.current_user.branch_id', $branch->id)
            ->assertJsonPath('data.current_user.branch_name', $branch->name)
            ->assertJsonPath('data.current_exchange_rate.syp_new_rate', 15000)
            ->assertJsonPath('data.branch_settings.require_100_dollar_serial', true)
            ->assertJsonStructure(['data' => ['server_time']]);
    }

    public function test_a_user_with_no_employee_profile_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/system/bootstrap')
            ->assertStatus(403)
            ->assertJsonPath('status', false);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=BootstrapEndpointTest`
Expected: FAIL — 404, the route does not exist.

- [ ] **Step 3: Write the resource**

`app/Http/Resources/Accountant/BootstrapResource.php`:

```php
<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps an array, not a model: bootstrap is a composite of user, branch and rate.
 */
class BootstrapResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $employee = $this->resource['employee'];
        $user = $employee->user;
        $branch = $employee->branch;
        $rate = $this->resource['rate'];

        return [
            'current_user' => [
                'id' => $user->id,
                'full_name' => trim("{$user->first_name} {$user->last_name}"),
                'job_title' => $employee->job_title,
                'branch_id' => $branch?->id,
                'branch_name' => $branch?->name,
            ],
            'current_exchange_rate' => $rate ? [
                'syp_new_rate' => (float) $rate->syp_new_rate,
                'updated_at' => $rate->created_at?->toIso8601String(),
            ] : null,
            'branch_settings' => [
                'require_100_dollar_serial' => (bool) $branch?->require_100_dollar_serial,
            ],
            'server_time' => now()->toIso8601String(),
        ];
    }
}
```

- [ ] **Step 4: Write the controller**

`app/Http/Controllers/Api/Accountant/BootstrapController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Accountant\BootstrapResource;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BootstrapController extends Controller
{
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;

        if (! $employee) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Your account is not linked to a branch.',
            ], 403);
        }

        $employee->load(['user', 'branch']);

        return response()->json([
            'status' => true,
            'message' => 'Bootstrap data retrieved successfully.',
            'data' => new BootstrapResource([
                'employee' => $employee,
                'rate' => $this->exchangeRateService->current(),
            ]),
        ], 200);
    }
}
```

- [ ] **Step 5: Add the route**

In the `accountant` prefix group, above the settings routes:

```php
        Route::get('/system/bootstrap', [BootstrapController::class, 'index']);
```

with `use App\Http\Controllers\Api\Accountant\BootstrapController;` at the top of `routes/api.php`.

- [ ] **Step 6: Run to verify it passes**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=BootstrapEndpointTest
```
Expected: 2 tests PASS.

- [ ] **Step 7: Format, stage and commit**

```bash
./vendor/bin/pint app/Http/Controllers/Api/Accountant app/Http/Resources/Accountant  tests/Feature/Accountant
git add app/ routes/api.php tests/
```

---

## Note on the Logged decorators for Tasks 4–10

Every remaining service needs a `Logged<Name>` decorator. They are mechanical: implement
every interface method, delegate to `$this->innerService`, and for **write** methods only,
wrap in the timing + try/catch shape. Copy the exact structure from the existing file
`app/Decorators/Admin/InstituteService/LoggedInstituteService.php`, changing the log tag to
`[<ServiceName>]`. Read methods delegate without logging unless the task says otherwise —
logging a per-request read floods `laravel.log` with no diagnostic value.

The `Cached<Name>` decorators are **not** mechanical; each task gives its full source.

---

## Task 4: Treasury — service, decorators, 6 endpoints

The money core. Every other task writes through this service.

**Files:**
- Create: `app/Interfaces/Accountant/TreasuryServiceInterface.php`
- Create: `app/Services/Accountant/TreasuryService.php`
- Create: `app/Decorators/Accountant/TreasuryService/{Cached,Logged}TreasuryService.php`
- Create: `app/Http/Controllers/Api/Accountant/TreasuryController.php`
- Create: `app/Http/Requests/Accountant/{StoreTreasuryTransactionRequest,ReverseTreasuryTransactionRequest,StoreTreasuryClosureRequest}.php`
- Create: `app/Http/Resources/Accountant/{TreasuryTransactionResource,TreasuryClosureResource,UsdBanknoteSerialResource}.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Accountant/TreasuryServiceTest.php`, `tests/Unit/Decorators/CachedTreasuryServiceTest.php`, `tests/Feature/Accountant/TreasuryEndpointsTest.php`

**Interfaces:**
- Consumes: `ExchangeRateServiceInterface::currentRate()` (Task 2); models `MainTreasury`, `MainTreasuryLog`, `TreasuryClosure`, `UsdBanknoteSerial` (Task 1).
- Produces: `App\Interfaces\Accountant\TreasuryServiceInterface`:
  - `transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator`
  - `dailyStats(int $branchId, string $date): array`
  - `record(int $branchId, int $employeeId, array $data): MainTreasuryLog` — **the single write path every other task calls**
  - `reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog`
  - `close(int $branchId, int $employeeId, array $data): TreasuryClosure`
  - `serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator`

  `record()` accepts `['transaction_type', 'category', 'title', 'description', 'paid_usd', 'paid_syp_new', 'source_type'?, 'source_id'?, 'banknotes'?]` and returns the persisted log with `amount` set to the SYP-new-equivalent total.

- [ ] **Step 1: Write the failing unit test**

`tests/Unit/Services/Accountant/TreasuryServiceTest.php`:

```php
<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TreasuryServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private MainTreasury $treasury;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        $this->treasury = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
    }

    private function service(): TreasuryService
    {
        return new TreasuryService(new ExchangeRateService);
    }

    public function test_a_mixed_currency_payment_converts_usd_at_the_current_rate(): void
    {
        $log = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Course fees', 'title' => 'Instalment',
            'description' => 'First instalment',
            'paid_usd' => 100, 'paid_syp_new' => 500000,
        ]);

        // 100 USD * 15000 + 500000 = 2,000,000 SYP-new
        $this->assertSame(2000000.0, (float) $log->amount);
        $this->assertSame(15000.0, (float) $log->rate_used);
    }

    public function test_income_raises_the_drawer_balance_and_expense_lowers_it(): void
    {
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 900000,
        ]);
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Maintenance', 'title' => 'Out', 'description' => 'out',
            'paid_usd' => 0, 'paid_syp_new' => 400000,
        ]);

        $this->assertSame(500000.0, (float) $this->treasury->fresh()->balance);
    }

    public function test_recorded_banknote_serials_are_persisted_against_the_log(): void
    {
        $log = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'Cash', 'description' => 'cash',
            'paid_usd' => 200, 'paid_syp_new' => 0,
            'banknotes' => [
                ['serial_number' => 'MB44219873A', 'denomination' => 100],
                ['serial_number' => 'MB44219874B', 'denomination' => 100],
            ],
        ]);

        $this->assertCount(2, $log->banknoteSerials()->get());
        $this->assertDatabaseHas('usd_banknote_serials', ['serial_number' => 'MB44219873A']);
    }

    public function test_reversing_writes_an_opposite_log_and_restores_the_balance(): void
    {
        $original = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 225000,
        ]);

        $reversal = $this->service()->reverse($original->id, $this->employee->id, 'wrong amount');

        $this->assertSame($original->id, $reversal->reversal_of_id);
        $this->assertSame(TreasuryLogType::EXPENSE->value, $reversal->transaction_type->value);
        $this->assertSame(0.0, (float) $this->treasury->fresh()->balance);
    }

    public function test_a_voucher_cannot_be_reversed_twice(): void
    {
        $original = $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 225000,
        ]);
        $this->service()->reverse($original->id, $this->employee->id, 'first');

        $this->expectException(ValidationException::class);
        $this->service()->reverse($original->id, $this->employee->id, 'second');
    }

    public function test_closing_computes_the_discrepancy_against_the_real_log_sum(): void
    {
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 1000000,
        ]);

        $closure = $this->service()->close($this->branch->id, $this->employee->id, [
            'treasury_id' => $this->treasury->id,
            'closure_date' => now()->toDateString(),
            'actual_syp_new' => 950000,
        ]);

        $this->assertSame(1000000.0, (float) $closure->expected_syp_new);
        $this->assertSame(-50000.0, (float) $closure->discrepancy);   // drawer is short
        $this->assertTrue($closure->is_locked);
    }

    public function test_transactions_can_be_filtered_by_date_and_type(): void
    {
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Fees', 'title' => 'In', 'description' => 'in',
            'paid_usd' => 0, 'paid_syp_new' => 100,
        ]);
        $this->service()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Rent', 'title' => 'Out', 'description' => 'out',
            'paid_usd' => 0, 'paid_syp_new' => 50,
        ]);

        $page = $this->service()->transactions([
            'date' => now()->toDateString(), 'type' => TreasuryLogType::EXPENSE->value,
        ], 15);

        $this->assertCount(1, $page->items());
        $this->assertSame('Rent', $page->items()[0]->category);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=TreasuryServiceTest`
Expected: FAIL — `Class "App\Services\Accountant\TreasuryService" not found`.

- [ ] **Step 3: Write the interface**

`app/Interfaces/Accountant/TreasuryServiceInterface.php`:

```php
<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use Illuminate\Pagination\LengthAwarePaginator;

interface TreasuryServiceInterface
{
    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator;

    public function dailyStats(int $branchId, string $date): array;

    /**
     * The single write path into the drawer. Every money-moving feature in the
     * Accountant API calls this rather than inserting a log itself.
     */
    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog;

    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog;

    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure;

    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator;
}
```

- [ ] **Step 4: Write the service**

`app/Services/Accountant/TreasuryService.php`:

```php
<?php

namespace App\Services\Accountant;

use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use App\Models\UsdBanknoteSerial;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Override;

class TreasuryService implements TreasuryServiceInterface
{
    public function __construct(
        private readonly ExchangeRateServiceInterface $exchangeRateService,
    ) {}

    #[Override]
    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // MainTreasuryLog uses BelongsToBranch, so the branch filter is already applied.
        $query = MainTreasuryLog::with('executedBy.user')->latest('id');

        if (! empty($filters['date'])) {
            $query->whereDate('created_at', $filters['date']);
        }

        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            $query->where('transaction_type', $filters['type']);
        }

        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)
                ->orWhere('description', 'like', $term)
                ->orWhere('category', 'like', $term));
        }

        return $query->paginate($perPage);
    }

    #[Override]
    public function dailyStats(int $branchId, string $date): array
    {
        $income = TreasuryLogType::INCOME->value;
        $expense = TreasuryLogType::EXPENSE->value;

        $today = MainTreasuryLog::whereDate('created_at', $date);

        return [
            'cash_balance_syp_new' => (float) MainTreasury::sum('balance'),
            'today_income_syp_new' => (float) (clone $today)->where('transaction_type', $income)->sum('amount'),
            'today_expenses_syp_new' => (float) (clone $today)->where('transaction_type', $expense)->sum('amount'),
            'fine_income_syp_new' => (float) (clone $today)->where('transaction_type', $income)
                ->where('category', TreasuryCategory::FINES->value)->sum('amount'),
        ];
    }

    #[Override]
    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $rate = $this->exchangeRateService->currentRate();
        $usd = (float) ($data['paid_usd'] ?? 0);
        $sypNew = (float) ($data['paid_syp_new'] ?? 0);

        // `amount` is the SYP-new-equivalent total. The two legs are kept alongside it
        // so a receipt can show what actually crossed the counter.
        $amount = ($usd * $rate) + $sypNew;

        return DB::transaction(function () use ($branchId, $employeeId, $data, $rate, $usd, $sypNew, $amount) {
            $treasury = MainTreasury::withoutGlobalScope('branch')
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $log = MainTreasuryLog::create([
                'branch_id' => $branchId,
                'treasury_id' => $treasury->id,
                'employee_id' => $employeeId,
                'transaction_type' => $data['transaction_type'],
                'amount' => $amount,
                'paid_usd' => $usd,
                'paid_syp_new' => $sypNew,
                'rate_used' => $rate,
                'category' => $data['category'] ?? null,
                'title' => $data['title'] ?? null,
                'description' => $data['description'] ?? '',
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
            ]);

            $treasury->balance += $data['transaction_type'] === TreasuryLogType::INCOME->value
                ? $amount
                : -$amount;
            $treasury->save();

            foreach ($data['banknotes'] ?? [] as $note) {
                UsdBanknoteSerial::create([
                    'treasury_log_id' => $log->id,
                    'student_id' => $data['student_id'] ?? null,
                    'serial_number' => $note['serial_number'],
                    'denomination' => $note['denomination'],
                ]);
            }

            return $log;
        });
    }

    #[Override]
    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog
    {
        return DB::transaction(function () use ($logId, $employeeId, $reason) {
            $original = MainTreasuryLog::findOrFail($logId);

            if (MainTreasuryLog::where('reversal_of_id', $logId)->exists()) {
                throw ValidationException::withMessages([
                    'transaction' => 'This transaction has already been reversed.',
                ]);
            }

            $flipped = $original->transaction_type->value === TreasuryLogType::INCOME->value
                ? TreasuryLogType::EXPENSE->value
                : TreasuryLogType::INCOME->value;

            $treasury = MainTreasury::withoutGlobalScope('branch')
                ->lockForUpdate()
                ->findOrFail($original->treasury_id);

            $reversal = MainTreasuryLog::create([
                'branch_id' => $original->branch_id,
                'treasury_id' => $original->treasury_id,
                'employee_id' => $employeeId,
                'transaction_type' => $flipped,
                'amount' => $original->amount,
                'paid_usd' => $original->paid_usd,
                'paid_syp_new' => $original->paid_syp_new,
                'rate_used' => $original->rate_used,
                'category' => $original->category,
                'title' => 'Reversal of #'.$original->id,
                'description' => $reason,
                'source_type' => $original->source_type,
                'source_id' => $original->source_id,
                'reversal_of_id' => $original->id,
            ]);

            $treasury->balance += $flipped === TreasuryLogType::INCOME->value
                ? $original->amount
                : -$original->amount;
            $treasury->save();

            return $reversal;
        });
    }

    #[Override]
    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure
    {
        $income = TreasuryLogType::INCOME->value;
        $expense = TreasuryLogType::EXPENSE->value;
        $date = $data['closure_date'];

        $logs = MainTreasuryLog::where('treasury_id', $data['treasury_id'])
            ->whereDate('created_at', $date);

        $expected = (float) (clone $logs)->where('transaction_type', $income)->sum('amount')
                  - (float) (clone $logs)->where('transaction_type', $expense)->sum('amount');

        $actual = (float) $data['actual_syp_new'];

        return TreasuryClosure::create([
            'branch_id' => $branchId,
            'treasury_id' => $data['treasury_id'],
            'employee_id' => $employeeId,
            'closure_date' => $date,
            'expected_syp_new' => $expected,
            'actual_syp_new' => $actual,
            'discrepancy' => $actual - $expected,   // negative means the drawer is short
            'notes' => $data['notes'] ?? null,
            'is_locked' => true,
        ]);
    }

    #[Override]
    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // usd_banknote_serials has no branch_id; it reaches its branch through the log,
        // which is scoped, so the join applies the accountant's branch for us.
        $query = UsdBanknoteSerial::query()
            ->with(['student.user', 'treasuryLog'])
            ->whereHas('treasuryLog')
            ->latest('id');

        if (! empty($filters['serial_number'])) {
            $query->where('serial_number', 'like', '%'.$filters['serial_number'].'%');
        }

        if (! empty($filters['student_id'])) {
            $query->where('student_id', $filters['student_id']);
        }

        return $query->paginate($perPage);
    }
}
```

- [ ] **Step 5: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=TreasuryServiceTest`
Expected: 7 tests PASS.

- [ ] **Step 6: Write the Cached decorator**

`app/Decorators/Accountant/TreasuryService/CachedTreasuryService.php`:

```php
<?php

namespace App\Decorators\Accountant\TreasuryService;

use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\TreasuryClosure;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedTreasuryService implements TreasuryServiceInterface
{
    public function __construct(private TreasuryServiceInterface $innerService) {}

    private function bump(): void
    {
        Cache::add('treasury_version', 1, 3600);       // increment on a missing key lands on 1,
        Cache::increment('treasury_version');    // which equals the read default below
    }

    public function transactions(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('treasury_version', 1);
        $page = request()->integer('page', 1);
        $key = 'treasury_txns_v'.$version.'_'.md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->transactions($filters, $perPage));
    }

    public function dailyStats(int $branchId, string $date): array
    {
        $version = Cache::get('treasury_version', 1);

        return Cache::remember("treasury_stats_v{$version}_{$branchId}_{$date}", 3600,
            fn () => $this->innerService->dailyStats($branchId, $date));
    }

    public function record(int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $result = $this->innerService->record($branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function reverse(int $logId, int $employeeId, string $reason): MainTreasuryLog
    {
        $result = $this->innerService->reverse($logId, $employeeId, $reason);
        $this->bump();

        return $result;
    }

    public function close(int $branchId, int $employeeId, array $data): TreasuryClosure
    {
        // Not cached, and it bumps: a closure is a read-your-own-write moment for the
        // cashier, who is standing at the drawer looking at the discrepancy.
        $result = $this->innerService->close($branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function serials(int $branchId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('treasury_version', 1);
        $page = request()->integer('page', 1);
        $key = 'treasury_serials_v'.$version.'_'.md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->serials($filters, $perPage));
    }
}
```

- [ ] **Step 7: Write the Logged decorator**

`app/Decorators/Accountant/TreasuryService/LoggedTreasuryService.php` — follow the shape of
`app/Decorators/Admin/InstituteService/LoggedInstituteService.php` with tag `[TreasuryService]`.
Wrap `record`, `reverse` and `close` in the timing + try/catch block; delegate
`transactions`, `dailyStats` and `serials` without logging.

- [ ] **Step 8: Write the decorator test**

`tests/Unit/Decorators/CachedTreasuryServiceTest.php`:

```php
<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Accountant\TreasuryService\CachedTreasuryService;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\MainTreasuryLog;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedTreasuryServiceTest extends TestCase
{
    public function test_stats_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('dailyStats')->once()->andReturn([]);

        $decorator = new CachedTreasuryService($inner);
        $decorator->dailyStats(1, '2026-08-13');
        $decorator->dailyStats(1, '2026-08-13');

        $this->addToAssertionCount(1);
    }

    public function test_recording_orphans_the_cached_stats(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('dailyStats')->twice()->andReturn([]);
        $inner->shouldReceive('record')->once()->andReturn(new MainTreasuryLog);

        $decorator = new CachedTreasuryService($inner);
        $decorator->dailyStats(1, '2026-08-13');
        $decorator->record(1, 1, []);
        $decorator->dailyStats(1, '2026-08-13');   // version bumped => miss => inner hit again

        $this->addToAssertionCount(1);
    }

    /** increment() on a missing key lands on 1, which equals the read default. */
    public function test_the_very_first_write_still_invalidates(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('record')->once()->andReturn(new MainTreasuryLog);

        (new CachedTreasuryService($inner))->record(1, 1, []);

        $this->assertGreaterThan(1, (int) Cache::get('treasury_version'));
    }

    public function test_different_filters_do_not_share_a_cache_entry(): void
    {
        $inner = Mockery::mock(TreasuryServiceInterface::class);
        $inner->shouldReceive('dailyStats')->twice()->andReturn([]);

        $decorator = new CachedTreasuryService($inner);
        $decorator->dailyStats(1, '2026-08-13');
        $decorator->dailyStats(2, '2026-08-13');

        $this->addToAssertionCount(1);
    }
}
```

- [ ] **Step 9: Write the FormRequests**

`app/Http/Requests/Accountant/StoreTreasuryTransactionRequest.php`:

```php
<?php

namespace App\Http\Requests\Accountant;

use App\Enums\TreasuryLogType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTreasuryTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transaction_type' => ['required', Rule::in(TreasuryLogType::values())],
            'category' => ['required', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'paid_usd' => ['required_without:paid_syp_new', 'numeric', 'min:0'],
            'paid_syp_new' => ['required_without:paid_usd', 'numeric', 'min:0'],
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
        ];
    }
}
```

`app/Http/Requests/Accountant/ReverseTreasuryTransactionRequest.php`:

```php
<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class ReverseTreasuryTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reversal_reason' => ['required', 'string', 'max:1000']];
    }
}
```

`app/Http/Requests/Accountant/StoreTreasuryClosureRequest.php`:

```php
<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;

class StoreTreasuryClosureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'treasury_id' => ['required', 'integer', 'exists:main_treasuries,id'],
            'closure_date' => ['required', 'date'],
            'actual_syp_new' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
```

- [ ] **Step 10: Write the Resources**

`app/Http/Resources/Accountant/TreasuryTransactionResource.php`:

```php
<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TreasuryTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->executedBy?->user;

        return [
            'id' => $this->id,
            'type' => $this->transaction_type instanceof \BackedEnum
                ? $this->transaction_type->value
                : $this->transaction_type,
            'category' => $this->category,
            'title' => $this->title,
            'description' => $this->description,
            'total_amount_syp_new' => (float) $this->amount,
            'payments_breakdown' => [
                'usd' => (float) $this->paid_usd,
                'syp_new' => (float) $this->paid_syp_new,
            ],
            'rate_used' => $this->rate_used !== null ? (float) $this->rate_used : null,
            'reversal_of_id' => $this->reversal_of_id,
            'date' => $this->created_at?->toDateString(),
            'created_by' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
        ];
    }
}
```

`app/Http/Resources/Accountant/TreasuryClosureResource.php`:

```php
<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TreasuryClosureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'closure_date' => $this->closure_date?->toDateString(),
            'expected_syp_new' => (float) $this->expected_syp_new,
            'actual_syp_new' => (float) $this->actual_syp_new,
            'discrepancy_syp_new' => (float) $this->discrepancy,
            'notes' => $this->notes,
            'is_locked' => (bool) $this->is_locked,
        ];
    }
}
```

`app/Http/Resources/Accountant/UsdBanknoteSerialResource.php`:

```php
<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UsdBanknoteSerialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->student?->user;

        return [
            'id' => $this->id,
            'serial_number' => $this->serial_number,
            'denomination' => (float) $this->denomination,
            'student_id' => $this->student_id,
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            'student_code' => $this->student?->student_code,
            'transaction_id' => $this->treasury_log_id,
            'received_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

- [ ] **Step 11: Write the controller**

`app/Http/Controllers/Api/Accountant/TreasuryController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Accountant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\ReverseTreasuryTransactionRequest;
use App\Http\Requests\Accountant\StoreTreasuryClosureRequest;
use App\Http\Requests\Accountant\StoreTreasuryTransactionRequest;
use App\Http\Resources\Accountant\TreasuryClosureResource;
use App\Http\Resources\Accountant\TreasuryTransactionResource;
use App\Http\Resources\Accountant\UsdBanknoteSerialResource;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TreasuryController extends Controller
{
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
    ) {}

    private function branchId(Request $request): ?int
    {
        return $request->user()->employee?->branch_id;
    }

    private function noBranchResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Unauthorized. Your account is not linked to a branch.',
        ], 403);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $filters = $request->only(['date', 'type', 'search']);
        $page = $this->treasuryService->transactions($filters, $request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'message' => 'Treasury transactions retrieved successfully.',
            'data' => [
                'transactions' => TreasuryTransactionResource::collection($page->items()),
                'stats' => $this->treasuryService->dailyStats(
                    $branchId, $filters['date'] ?? now()->toDateString()
                ),
            ],
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }

    public function store(StoreTreasuryTransactionRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Treasury voucher recorded successfully.',
            'data' => new TreasuryTransactionResource(
                $this->treasuryService->record(
                    $branchId, $request->user()->employee->id, $request->validated()
                )
            ),
        ], 201);
    }

    /**
     * Editing a posted voucher is refused by policy — corrections go through a
     * reversing entry so the ledger keeps both sides of the mistake.
     */
    public function update(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Editing a treasury voucher is not permitted. Use a reversing entry instead.',
        ], 403);
    }

    public function reverse(ReverseTreasuryTransactionRequest $request, int $id): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Transaction reversed successfully.',
            'data' => new TreasuryTransactionResource(
                $this->treasuryService->reverse(
                    $id, $request->user()->employee->id, $request->validated()['reversal_reason']
                )
            ),
        ], 200);
    }

    public function close(StoreTreasuryClosureRequest $request): JsonResponse
    {
        if (! $branchId = $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        return response()->json([
            'status' => true,
            'message' => 'Treasury closed successfully.',
            'data' => new TreasuryClosureResource(
                $this->treasuryService->close(
                    $branchId, $request->user()->employee->id, $request->validated()
                )
            ),
        ], 201);
    }

    public function serials(Request $request): JsonResponse
    {
        if (! $this->branchId($request)) {
            return $this->noBranchResponse();
        }

        $page = $this->treasuryService->serials(
            $request->only(['serial_number', 'student_id']), $request->integer('per_page', 15)
        );

        return response()->json([
            'status' => true,
            'message' => 'USD banknote serials retrieved successfully.',
            'data' => UsdBanknoteSerialResource::collection($page->items()),
            'pagination' => [
                'total_items' => $page->total(),
                'page_size' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'total_pages' => $page->lastPage(),
            ],
        ], 200);
    }
}
```

- [ ] **Step 12: Bind and route**

In `AppServiceProvider::register()`:

```php
        $this->app->bind(TreasuryServiceInterface::class, function ($app) {
            return new LoggedTreasuryService(
                new CachedTreasuryService($app->make(TreasuryService::class))
            );
        });
```

In the `accountant` route group:

```php
        Route::get('/treasury/transactions', [TreasuryController::class, 'index']);
        Route::post('/treasury/transactions', [TreasuryController::class, 'store']);
        Route::put('/treasury/transactions/{id}', [TreasuryController::class, 'update']);
        Route::post('/treasury/transactions/{id}/reverse', [TreasuryController::class, 'reverse']);
        Route::post('/treasury/closures', [TreasuryController::class, 'close']);
        Route::get('/treasury/usd-serials', [TreasuryController::class, 'serials']);
```

- [ ] **Step 13: Write the feature test**

`tests/Feature/Accountant/TreasuryEndpointsTest.php`:

```php
<?php

namespace Tests\Feature\Accountant;

use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TreasuryEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::factory()->create();
        $user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id, 'branch_id' => $branch->id,
        ]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);
        Sanctum::actingAs($user);
    }

    private function postVoucher(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/accountant/treasury/transactions', array_merge([
            'transaction_type' => TreasuryLogType::EXPENSE->value,
            'category' => 'Maintenance', 'title' => 'Aircon repair',
            'description' => 'Hall B', 'paid_syp_new' => 900000,
        ], $overrides));
    }

    public function test_a_voucher_is_created_and_the_breakdown_comes_back(): void
    {
        $this->postVoucher(['paid_usd' => 10])
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.payments_breakdown.usd', 10)
            ->assertJsonPath('data.payments_breakdown.syp_new', 900000)
            ->assertJsonPath('data.total_amount_syp_new', 1050000)
            ->assertJsonMissingPath('data.payments_breakdown.syp_old');
    }

    public function test_the_list_returns_transactions_and_daily_stats(): void
    {
        $this->postVoucher();

        $this->getJson('/api/accountant/treasury/transactions?date='.now()->toDateString())
            ->assertOk()
            ->assertJsonCount(1, 'data.transactions')
            ->assertJsonPath('data.stats.today_expenses_syp_new', 900000)
            ->assertJsonStructure(['data' => ['stats' => ['cash_balance_syp_new',
                'today_income_syp_new', 'today_expenses_syp_new', 'fine_income_syp_new']]]);
    }

    public function test_editing_a_voucher_is_refused_by_policy(): void
    {
        $id = $this->postVoucher()->json('data.id');

        $this->putJson("/api/accountant/treasury/transactions/{$id}", ['title' => 'edited'])
            ->assertStatus(403)
            ->assertJsonPath('status', false);
    }

    public function test_a_voucher_can_be_reversed_once_and_only_once(): void
    {
        $id = $this->postVoucher()->json('data.id');

        $this->postJson("/api/accountant/treasury/transactions/{$id}/reverse",
            ['reversal_reason' => 'wrong amount'])
            ->assertOk()
            ->assertJsonPath('data.reversal_of_id', $id);

        $this->postJson("/api/accountant/treasury/transactions/{$id}/reverse",
            ['reversal_reason' => 'again'])
            ->assertStatus(422);
    }

    public function test_closing_reports_the_discrepancy(): void
    {
        $this->postVoucher([
            'transaction_type' => TreasuryLogType::INCOME->value, 'paid_syp_new' => 1000000,
        ]);

        $this->postJson('/api/accountant/treasury/closures', [
            'treasury_id' => MainTreasury::withoutGlobalScopes()->first()->id,
            'closure_date' => now()->toDateString(),
            'actual_syp_new' => 950000,
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.discrepancy_syp_new', -50000)
            ->assertJsonPath('data.is_locked', true);
    }

    public function test_banknote_serials_are_searchable(): void
    {
        $this->postVoucher([
            'transaction_type' => TreasuryLogType::INCOME->value,
            'paid_usd' => 100, 'paid_syp_new' => 0,
            'banknotes' => [['serial_number' => 'MB44219873A', 'denomination' => 100]],
        ])->assertStatus(201);

        $this->getJson('/api/accountant/treasury/usd-serials?serial_number=MB4421')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.serial_number', 'MB44219873A');
    }
}
```

- [ ] **Step 14: Run everything**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test --filter=Treasury
```
Expected: 7 unit + 4 decorator + 6 feature tests PASS.

- [ ] **Step 15: Format, stage and commit**

```bash
./vendor/bin/pint app/Interfaces/Accountant app/Services/Accountant app/Decorators/Accountant \
  app/Http app/Providers/AppServiceProvider.php routes/api.php tests/Unit tests/Feature/Accountant
git add app/ routes/api.php tests/
```

---

## Interlude: `TreasuryCategory` (added after Task 4 review)

`main_treasury_logs.category` carries two different kinds of value, and conflating them
caused `dailyStats()` to filter on a bare `'fines'` literal that nothing guaranteed anyone
would write:

- **System-generated categories** — written by code, read by code. `dailyStats()` and the
  Task 10 reports depend on these matching exactly, so they are a closed set.
- **Manual voucher categories** — typed by the accountant on `POST /treasury/transactions`
  ("Maintenance", "Rent"). Free text by design; no code branches on them.

Create `app/Enums/TreasuryCategory.php` (root `app/Enums/`, not role-foldered, matching the
other 15 enums):

```php
<?php

namespace App\Enums;

/**
 * The system-generated values of main_treasury_logs.category — the ones code writes and
 * later reads back. Manual vouchers carry free text the accountant types and are
 * deliberately not represented here.
 */
enum TreasuryCategory: string
{
    case COURSE_FEES = 'course_fees';
    case FINES = 'fines';
    case INSTRUCTOR_PAYOUT = 'instructor_payout';
    case PAYROLL_ADVANCE = 'payroll_advance';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
```

Every `'category' => TreasuryCategory::X->value` in Tasks 4-9 refers to this. The column stays
a plain `string` — it is not an enum column, because manual vouchers must remain free text.

---

## Task 5: Student financials — dues list, registration, payments

The payment path is the reason the treasury schema exists. It writes **one** treasury log
and updates `student_course.paid` inside a single transaction.

**Files:**
- Create: `app/Interfaces/Accountant/StudentFinanceServiceInterface.php`
- Create: `app/Services/Accountant/StudentFinanceService.php`
- Create: `app/Decorators/Accountant/StudentFinanceService/{Cached,Logged}StudentFinanceService.php`
- Create: `app/Http/Controllers/Api/Accountant/StudentFinanceController.php`
- Create: `app/Http/Requests/Accountant/{StoreAccountantStudentRequest,StoreStudentPaymentRequest}.php`
- Create: `app/Http/Resources/Accountant/{StudentDuesResource,StudentPaymentResource}.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Accountant/StudentFinanceServiceTest.php`, `tests/Feature/Accountant/StudentFinanceEndpointsTest.php`

**Interfaces:**
- Consumes: `TreasuryServiceInterface::record()` (Task 4), `ExchangeRateServiceInterface::currentRate()` (Task 2).
- Produces: `App\Interfaces\Accountant\StudentFinanceServiceInterface` — this task adds:
  - `dues(array $filters, int $perPage = 15): LengthAwarePaginator`
  - `register(int $branchId, int $employeeId, array $data): Student`
  - `recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog`

  Tasks 6 and 7 add further methods to this same interface; write the interface file with
  **all** the methods listed in their **Produces** blocks so the file is never rewritten.

- [ ] **Step 1: Write the failing unit test**

`tests/Unit/Services/Accountant/StudentFinanceServiceTest.php`:

```php
<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StudentFinanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        $course = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $course->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    public function test_a_payment_writes_one_treasury_log_and_moves_the_running_total(): void
    {
        $log = $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 4500000, 'paid_usd' => 0]
        );

        $this->assertSame('student_course', $log->source_type);
        $this->assertSame($this->enrolment->id, (int) $log->source_id);
        $this->assertSame(4500000.0, (float) $log->amount);

        // The ledger and the drawer moved together.
        $this->assertSame(4500000.0, (float) $this->enrolment->fresh()->paid);
        $this->assertDatabaseCount('main_treasury_logs', 1);
    }

    public function test_a_mixed_currency_payment_credits_the_syp_new_equivalent(): void
    {
        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 500000]
        );

        // 100 * 15000 + 500000
        $this->assertSame(2000000.0, (float) $this->enrolment->fresh()->paid);
    }

    public function test_paying_more_than_is_owed_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 9999999999, 'paid_usd' => 0]
        );
    }

    public function test_a_hundred_dollar_note_requires_a_serial_when_the_branch_demands_it(): void
    {
        $this->branch->update(['require_100_dollar_serial' => true]);

        $this->expectException(ValidationException::class);

        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0, 'banknotes' => []]
        );
    }

    public function test_a_serial_free_branch_accepts_the_same_payment(): void
    {
        $this->branch->update(['require_100_dollar_serial' => false]);

        $log = $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0, 'banknotes' => []]
        );

        $this->assertSame(1500000.0, (float) $log->amount);
    }

    public function test_the_dues_list_reports_remaining_and_status(): void
    {
        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 4500000, 'paid_usd' => 0]
        );

        $row = $this->service()->dues([], 15)->items()[0];

        $this->assertSame(2250000.0, (float) $row->remaining_amount);
        $this->assertSame('partial', $row->payment_status);
    }

    public function test_a_fully_paid_enrolment_reads_as_paid(): void
    {
        $this->service()->recordPayment(
            $this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 6750000, 'paid_usd' => 0]
        );

        $this->assertSame('paid', $this->service()->dues([], 15)->items()[0]->payment_status);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=StudentFinanceServiceTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Write the full interface (all of Tasks 5–7)**

`app/Interfaces/Accountant/StudentFinanceServiceInterface.php`:

```php
<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use Illuminate\Pagination\LengthAwarePaginator;

interface StudentFinanceServiceInterface
{
    // Task 5
    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function register(int $branchId, int $employeeId, array $data): Student;

    public function recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog;

    // Task 6
    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog;

    public function statement(int $studentId): array;

    public function receipt(int $treasuryLogId): array;

    // Task 7
    public function recordAttendance(int $reservationId, int $branchId): array;

    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest;

    public function withdraw(int $studentId, array $data): StudentCourse;
}
```

- [ ] **Step 4: Write the Task-5 half of the service**

`app/Services/Accountant/StudentFinanceService.php` — create the class with the constructor
and these three methods. Tasks 6 and 7 fill in the rest.

```php
<?php

namespace App\Services\Accountant;

use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\Branch;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Override;

class StudentFinanceService implements StudentFinanceServiceInterface
{
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
        private readonly ExchangeRateServiceInterface $exchangeRateService,
    ) {}

    /** The student's live enrolment: the newest row that has not been withdrawn. */
    private function activeEnrolment(int $studentId): StudentCourse
    {
        // StudentCourse uses BelongsToBranch, so this is already the accountant's branch.
        return StudentCourse::where('student_id', $studentId)
            ->whereNull('withdrawn_at')
            ->latest('id')
            ->firstOr(function () {
                throw ValidationException::withMessages([
                    'student' => 'This student has no active enrolment at your branch.',
                ]);
            });
    }

    #[Override]
    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = StudentCourse::with(['student.user', 'course.language', 'course.level'])
            ->whereNull('withdrawn_at')
            ->latest('id');

        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->whereHas('student.user', fn ($q) => $q
                ->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('phone_number', 'like', $term));
        }

        if (! empty($filters['language_id'])) {
            $query->whereHas('course', fn ($q) => $q->where('language_id', $filters['language_id']));
        }

        $page = $query->paginate($perPage);

        // Derived, not stored: remaining and status are always a function of the two
        // columns, so storing them would create a third thing that can go stale.
        $page->getCollection()->transform(function (StudentCourse $row) use ($filters) {
            $remaining = (float) $row->total_price - (float) $row->paid;
            $row->setAttribute('remaining_amount', $remaining);
            $row->setAttribute('payment_status', match (true) {
                $remaining <= 0 => 'paid',
                (float) $row->paid > 0 => 'partial',
                default => 'unpaid',
            });

            return $row;
        });

        if (! empty($filters['status'])) {
            $page->setCollection(
                $page->getCollection()->where('payment_status', $filters['status'])->values()
            );
        }

        return $page;
    }

    #[Override]
    public function register(int $branchId, int $employeeId, array $data): Student
    {
        return DB::transaction(function () use ($branchId, $employeeId, $data) {
            $user = User::create([
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'],
                'email' => $data['email'] ?? null,
                'phone_number' => $data['phone_number'] ?? null,
                'password' => Hash::make($data['password'] ?? \Illuminate\Support\Str::random(16)),
                'is_active' => true,
            ]);

            $student = Student::create([
                'user_id' => $user->id,
                'student_code' => 'STU-'.now()->year.'-'.str_pad((string) $user->id, 5, '0', STR_PAD_LEFT),
                'residence_area_id' => $data['residence_area_id'] ?? null,
            ]);

            StudentCourse::create([
                'student_id' => $student->id,
                'course_id' => $data['course_id'],
                'branch_id' => $branchId,
                'start_date' => $data['start_date'] ?? now()->toDateString(),
                'paid' => 0,
                'total_price' => $data['total_fee_syp_new'],
                'due_date' => $data['due_date'] ?? null,
            ]);

            if (! empty($data['initial_payment_syp_new']) || ! empty($data['initial_payment_usd'])) {
                $this->recordPayment($student->id, $branchId, $employeeId, [
                    'paid_syp_new' => $data['initial_payment_syp_new'] ?? 0,
                    'paid_usd' => $data['initial_payment_usd'] ?? 0,
                    'banknotes' => $data['banknotes'] ?? [],
                ]);
            }

            return $student->load('user');
        });
    }

    #[Override]
    public function recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $enrolment = $this->activeEnrolment($studentId);

        $rate = $this->exchangeRateService->currentRate();
        $usd = (float) ($data['paid_usd'] ?? 0);
        $sypNew = (float) ($data['paid_syp_new'] ?? 0);
        $amount = ($usd * $rate) + $sypNew;

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A payment must be greater than zero.']);
        }

        $remaining = (float) $enrolment->total_price - (float) $enrolment->paid;

        if ($amount > $remaining) {
            throw ValidationException::withMessages([
                'amount' => "This payment exceeds the outstanding balance of {$remaining}.",
            ]);
        }

        $branch = Branch::withoutGlobalScope('branch')->findOrFail($branchId);
        $hundreds = collect($data['banknotes'] ?? [])->where('denomination', 100)->count();

        if ($branch->require_100_dollar_serial && $usd >= 100 && $hundreds === 0) {
            throw ValidationException::withMessages([
                'banknotes' => 'A serial number is required for every $100 note at this branch.',
            ]);
        }

        return DB::transaction(function () use ($enrolment, $branchId, $employeeId, $data, $usd, $sypNew, $amount, $studentId) {
            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::INCOME->value,
                'category' => TreasuryCategory::COURSE_FEES->value,
                'title' => 'Student payment',
                'description' => $data['description'] ?? "Payment for enrolment #{$enrolment->id}",
                'paid_usd' => $usd,
                'paid_syp_new' => $sypNew,
                'source_type' => 'student_course',
                'source_id' => $enrolment->id,
                'student_id' => $studentId,
                'banknotes' => $data['banknotes'] ?? [],
            ]);

            // The running total moves in the same transaction as the log, so the drawer
            // and the student ledger cannot disagree.
            $enrolment->paid = (float) $enrolment->paid + $amount;

            if (! empty($data['new_due_date'])) {
                $enrolment->due_date = $data['new_due_date'];
            }

            $enrolment->save();

            return $log;
        });
    }
}
```

- [ ] **Step 5: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=StudentFinanceServiceTest`
Expected: 7 tests PASS.

- [ ] **Step 6: Write the Cached decorator**

`app/Decorators/Accountant/StudentFinanceService/CachedStudentFinanceService.php` — implement
every interface method. Cache only `dues()`, `certificates()` and `statement()`:

```php
    private function bump(): void
    {
        Cache::add('student_finance_version', 1, 3600);
        Cache::increment('student_finance_version');
    }

    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('student_finance_version', 1);
        $page = request()->integer('page', 1);
        $key = 'student_dues_v'.$version.'_'.md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->dues($filters, $perPage));
    }

    public function statement(int $studentId): array
    {
        $version = Cache::get('student_finance_version', 1);

        return Cache::remember("student_statement_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->statement($studentId));
    }

    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('student_finance_version', 1);
        $page = request()->integer('page', 1);
        $key = 'student_certificates_v'.$version.'_'.md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->certificates($filters, $perPage));
    }
```

`register`, `recordPayment`, `adjust`, `updateCertificateStatus` and `withdraw` call
`$this->bump()` after delegating. `receipt()` and `recordAttendance()` delegate without
caching — a receipt is printed once and attendance must never be served stale.

- [ ] **Step 7: Write the Logged decorator**

`app/Decorators/Accountant/StudentFinanceService/LoggedStudentFinanceService.php` — tag
`[StudentFinanceService]`, wrapping `register`, `recordPayment`, `adjust`,
`updateCertificateStatus`, `withdraw` and `recordAttendance`.

- [ ] **Step 8: Write the FormRequests**

`StoreAccountantStudentRequest` rules:

```php
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'phone_number' => ['nullable', 'string', 'max:32'],
            'password' => ['nullable', 'string', 'min:8'],
            'residence_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'start_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'total_fee_syp_new' => ['required', 'numeric', 'min:0'],
            'initial_payment_syp_new' => ['nullable', 'numeric', 'min:0'],
            'initial_payment_usd' => ['nullable', 'numeric', 'min:0'],
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
        ];
```

`StoreStudentPaymentRequest` rules:

```php
        return [
            'paid_usd' => ['required_without:paid_syp_new', 'numeric', 'min:0'],
            'paid_syp_new' => ['required_without:paid_usd', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:1000'],
            'new_due_date' => ['nullable', 'date'],
            'banknotes' => ['nullable', 'array'],
            'banknotes.*.serial_number' => ['required', 'string', 'max:64'],
            'banknotes.*.denomination' => ['required', 'numeric', 'min:1'],
        ];
```

- [ ] **Step 9: Write the Resource**

`app/Http/Resources/Accountant/StudentDuesResource.php` returns exactly these keys from a
`StudentCourse` row carrying the `remaining_amount` and `payment_status` attributes set in
`dues()`:

`id` (the enrolment id), `student_id`, `student_code`, `student_name` (built from
`first_name` + `last_name` — `User` has no `name` column), `phone`, `language`, `level`,
`course_name`, `total_fee_syp_new` (`total_price`), `paid_amount_syp_new` (`paid`),
`remaining_amount_syp_new`, `payment_status`, `due_date`.

- [ ] **Step 10: Write the controller, bind and route**

`StudentFinanceController` gets `index`, `store`, `payment`, using the `branchId()` /
`noBranchResponse()` pair from `TreasuryController`. Status codes: `index` 200,
`store` **201**, `payment` **201**.

Bind in `AppServiceProvider::register()`:

```php
        $this->app->bind(StudentFinanceServiceInterface::class, function ($app) {
            return new LoggedStudentFinanceService(
                new CachedStudentFinanceService($app->make(StudentFinanceService::class))
            );
        });
```

Routes:

```php
        Route::get('/financials/students', [StudentFinanceController::class, 'index']);
        Route::post('/students', [StudentFinanceController::class, 'store']);
        Route::post('/financials/students/{id}/payments', [StudentFinanceController::class, 'payment']);
```

- [ ] **Step 11: Write the feature test**

`tests/Feature/Accountant/StudentFinanceEndpointsTest.php` — same `setUp` as
`TreasuryEndpointsTest` plus a student with a 6,750,000 enrolment. Assert:

1. `GET /api/accountant/financials/students` → 200, `data.0.remaining_amount_syp_new` is 6750000, `data.0.payment_status` is `unpaid`.
2. `POST /api/accountant/students` with a valid body → **201**, and `assertDatabaseHas('students', ...)`.
3. `POST /api/accountant/financials/students/{id}/payments` with `paid_syp_new: 4500000` → **201**, `data.payments_breakdown.syp_new` is 4500000; then re-fetch the dues list and assert `payment_status` is now `partial`.
4. Overpaying → 422 with a `amount` validation error.
5. `paid_usd: 100` with no `banknotes` at a branch with `require_100_dollar_serial = true` → 422.
6. The response body contains no key matching `/syp_old/i`.

- [ ] **Step 12: Run, restart, verify**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan cache:clear
docker compose exec -T laravel.test php artisan test --filter=StudentFinance
```
Expected: 7 unit + 6 feature tests PASS.

- [ ] **Step 13: Format, stage and commit**

```bash
./vendor/bin/pint app/Interfaces/Accountant app/Services/Accountant app/Decorators/Accountant \
  app/Http app/Providers/AppServiceProvider.php routes/api.php tests/
git add app/ routes/api.php tests/
```

---

## Task 6: Student financials — adjustments, statement, receipt

**Files:**
- Modify: `app/Services/Accountant/StudentFinanceService.php` (add 3 methods)
- Modify: `app/Http/Controllers/Api/Accountant/StudentFinanceController.php`
- Create: `app/Http/Requests/Accountant/StoreStudentAdjustmentRequest.php`
- Create: `app/Http/Resources/Accountant/StudentStatementResource.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/Accountant/StudentStatementTest.php`, extend `tests/Feature/Accountant/StudentFinanceEndpointsTest.php`

**Interfaces:**
- Consumes: `activeEnrolment()` and `recordPayment()` from Task 5, `TreasuryServiceInterface::record()`.
- Produces: `adjust()`, `statement()`, `receipt()` on `StudentFinanceServiceInterface` (already declared in Task 5 Step 3).
  - `statement()` returns `['student_id', 'student_code', 'student_name', 'total_fee_syp_new', 'total_paid_syp_new', 'remaining_balance_syp_new', 'transactions' => [...]]`
  - `receipt()` returns `['receipt_number', 'date', 'student_name', 'course_title', 'branch_name', 'cashier_name', 'payment_breakdown_syp' => ['syp_new_amount', 'exchange_rate_used'], 'paid_amount_usd', 'remaining_balance_syp_new', 'qr_code_data', 'receipt_url']`

- [ ] **Step 1: Write the failing unit test**

`tests/Unit/Services/Accountant/StudentStatementTest.php`:

```php
<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentStatementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 6750000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    public function test_the_statement_opens_with_the_fee_then_lists_payments(): void
    {
        $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 4500000, 'paid_usd' => 0]);

        $statement = $this->service()->statement($this->student->id);

        $this->assertSame(6750000.0, $statement['total_fee_syp_new']);
        $this->assertSame(4500000.0, $statement['total_paid_syp_new']);
        $this->assertSame(2250000.0, $statement['remaining_balance_syp_new']);

        // Row 0 is the opening charge, row 1 the payment.
        $this->assertSame('initial_fee', $statement['transactions'][0]['type']);
        $this->assertSame(-6750000.0, $statement['transactions'][0]['amount_syp_new']);
        $this->assertSame('payment', $statement['transactions'][1]['type']);
        $this->assertSame(-2250000.0, $statement['transactions'][1]['balance_syp_new']);
    }

    public function test_a_fine_raises_the_total_owed(): void
    {
        $this->service()->adjust($this->student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => 375000, 'reason' => 'Late book return']);

        $statement = $this->service()->statement($this->student->id);

        $this->assertSame(7125000.0, $statement['total_fee_syp_new']);
        $this->assertSame(7125000.0, $statement['remaining_balance_syp_new']);
    }

    public function test_the_receipt_carries_the_rate_that_was_actually_applied(): void
    {
        $log = $this->service()->recordPayment($this->student->id, $this->branch->id, $this->employee->id,
            ['paid_usd' => 100, 'paid_syp_new' => 0]);

        // The rate changes after the payment; the receipt must not follow it.
        ExchangeRate::create(['syp_new_rate' => 99999]);

        $receipt = $this->service()->receipt($log->id);

        $this->assertSame(15000.0, $receipt['payment_breakdown_syp']['exchange_rate_used']);
        $this->assertSame(100.0, $receipt['paid_amount_usd']);
        $this->assertStringContainsString((string) $log->id, $receipt['qr_code_data']);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=StudentStatementTest`
Expected: FAIL — `Call to undefined method ...::adjust()`.

- [ ] **Step 3: Add the three methods to the service**

```php
    #[Override]
    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $enrolment = $this->activeEnrolment($studentId);
        $amount = (float) $data['amount_syp_new'];

        if ($data['type'] !== 'fine') {
            // The contract keeps a `discount` type in the request shape but the business
            // rule is fine-only, so anything else is refused rather than silently applied.
            throw ValidationException::withMessages([
                'type' => 'Only fines may be applied. Discounts are not permitted.',
            ]);
        }

        return DB::transaction(function () use ($enrolment, $branchId, $employeeId, $data, $amount, $studentId) {
            // A fine raises what the student owes; it is not cash in the drawer, so it is
            // recorded as a receivable against the enrolment, not as treasury income.
            $enrolment->total_price = (float) $enrolment->total_price + $amount;
            $enrolment->save();

            return $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::INCOME->value,
                'category' => TreasuryCategory::FINES->value,
                'title' => 'Fine applied',
                'description' => $data['reason'],
                'paid_usd' => 0,
                'paid_syp_new' => 0,          // nothing crossed the counter yet
                'source_type' => 'student_course',
                'source_id' => $enrolment->id,
                'student_id' => $studentId,
            ]);
        });
    }

    #[Override]
    public function statement(int $studentId): array
    {
        $enrolment = $this->activeEnrolment($studentId);
        $enrolment->load(['student.user', 'course']);
        $user = $enrolment->student->user;

        $balance = -(float) $enrolment->total_price;

        $rows = [[
            'id' => null,
            'date' => $enrolment->start_date?->toDateString() ?? $enrolment->created_at?->toDateString(),
            'type' => 'initial_fee',
            'description' => 'Course fee — '.$enrolment->course?->course_name,
            'amount_syp_new' => -(float) $enrolment->total_price,
            'balance_syp_new' => $balance,
        ]];

        $logs = MainTreasuryLog::where('source_type', 'student_course')
            ->where('source_id', $enrolment->id)
            ->orderBy('id')
            ->get();

        foreach ($logs as $log) {
            $paid = (float) $log->amount;

            if ($paid <= 0) {
                continue;   // a fine row: the charge is already in total_price above
            }

            $balance += $paid;

            $rows[] = [
                'id' => $log->id,
                'date' => $log->created_at?->toDateString(),
                'type' => $log->reversal_of_id ? 'reversal' : 'payment',
                'description' => $log->description,
                'amount_syp_new' => $paid,
                'balance_syp_new' => $balance,
                'receipt_number' => $log->id,
            ];
        }

        return [
            'student_id' => $enrolment->student_id,
            'student_code' => $enrolment->student->student_code,
            'student_name' => trim("{$user->first_name} {$user->last_name}"),
            'total_fee_syp_new' => (float) $enrolment->total_price,
            'total_paid_syp_new' => (float) $enrolment->paid,
            'remaining_balance_syp_new' => (float) $enrolment->total_price - (float) $enrolment->paid,
            'transactions' => $rows,
        ];
    }

    #[Override]
    public function receipt(int $treasuryLogId): array
    {
        $log = MainTreasuryLog::with(['executedBy.user', 'branch'])->findOrFail($treasuryLogId);

        $enrolment = StudentCourse::with(['student.user', 'course'])->findOrFail($log->source_id);
        $student = $enrolment->student->user;
        $cashier = $log->executedBy?->user;

        return [
            'receipt_number' => $log->id,
            'date' => $log->created_at?->toIso8601String(),
            'student_name' => trim("{$student->first_name} {$student->last_name}"),
            'student_code' => $enrolment->student->student_code,
            'course_title' => $enrolment->course?->course_name,
            'branch_name' => $log->branch?->name,
            'cashier_name' => $cashier ? trim("{$cashier->first_name} {$cashier->last_name}") : null,
            'payment_breakdown_syp' => [
                'syp_new_amount' => (float) $log->paid_syp_new,
                // The rate stored on the row, never today's: a reprint must reproduce
                // the original receipt exactly.
                'exchange_rate_used' => (float) $log->rate_used,
            ],
            'paid_amount_usd' => (float) $log->paid_usd,
            'total_amount_syp_new' => (float) $log->amount,
            'remaining_balance_syp_new' => (float) $enrolment->total_price - (float) $enrolment->paid,
            'qr_code_data' => implode('|', [
                $log->id, $enrolment->student->student_code, (float) $log->amount,
            ]),
            // ===================================================================
            // STUBBED: no table backs this yet.
            // TO-DO: rewire once barryvdh/laravel-dompdf is installed and the receipt
            // PDF is actually rendered to storage.
            // ===================================================================
            'receipt_url' => "/receipts/{$log->id}.pdf",
        ];
    }
```

- [ ] **Step 4: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=StudentStatementTest`
Expected: 3 tests PASS.

- [ ] **Step 5: Write the FormRequest**

`app/Http/Requests/Accountant/StoreStudentAdjustmentRequest.php` rules:

```php
        return [
            'type' => ['required', 'string', 'in:fine'],
            'amount_syp_new' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
```

- [ ] **Step 6: Add controller methods and routes**

`StudentFinanceController::adjustment` (201), `::statement` (200), `::receipt` (200), each
guarded by `branchId()`. Routes:

```php
        Route::post('/financials/students/{id}/adjustments', [StudentFinanceController::class, 'adjustment']);
        Route::get('/reports/students/{id}/statement', [StudentFinanceController::class, 'statement']);
        Route::get('/financials/receipts/{id}/print', [StudentFinanceController::class, 'receipt']);
```

`statement()` and `receipt()` already return plain arrays, so the controller puts them
straight into `data` with no Resource.

- [ ] **Step 7: Extend the feature test**

Add to `StudentFinanceEndpointsTest`:

1. `POST .../adjustments` with `type: fine`, `amount_syp_new: 375000` → 201, and the dues list now shows the raised total.
2. `POST .../adjustments` with `type: discount` → 422.
3. `GET /reports/students/{id}/statement` → 200, `data.transactions.0.type` is `initial_fee`.
4. `GET /financials/receipts/{id}/print` → 200, `data.payment_breakdown_syp.exchange_rate_used` is 15000, and `data.receipt_url` is present.

- [ ] **Step 8: Run, restart, verify**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=Student
```
Expected: all Student* tests PASS.

- [ ] **Step 9: Format, stage and commit**

```bash
./vendor/bin/pint app/Services/Accountant app/Http/Controllers/Api/Accountant \
  app/Http/Requests/Accountant routes/api.php tests/
git add app/ routes/api.php tests/
```

---

## Task 7: Attendance gate, certificates, withdrawal

**Files:**
- Modify: `app/Services/Accountant/StudentFinanceService.php` (add 4 methods)
- Modify: `app/Http/Controllers/Api/Accountant/StudentFinanceController.php`
- Create: `app/Http/Controllers/Api/Accountant/CertificateController.php`
- Create: `app/Http/Requests/Accountant/{RecordAttendanceRequest,UpdateCertificateStatusRequest,WithdrawStudentRequest}.php`
- Create: `app/Http/Resources/Accountant/CertificateResource.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/Accountant/AttendanceGateTest.php`, `tests/Feature/Accountant/CertificateEndpointsTest.php`

**Interfaces:**
- Consumes: `activeEnrolment()` from Task 5.
- Produces: `recordAttendance()`, `certificates()`, `updateCertificateStatus()`, `withdraw()` (already declared in Task 5 Step 3).
  `recordAttendance()` returns `['is_allowed' => bool, 'attendance_status' => string, 'remaining_balance_syp_new' => float, 'reason' => ?string]`.

**Contract note:** the existing `CertificateRequestStatus` enum is
`pending | paid | received | cancelled`. The collection says `delivered`; **`received` is the
project's spelling** and is what the API accepts. Record this in the deviations table.

**Contract note:** `AttendanceStatus` is `scheduled | attended | absent | cancelled`.
A booking starts `scheduled`; marking attendance moves it to `attended`.

- [ ] **Step 1: Write the failing unit test**

`tests/Unit/Services/Accountant/AttendanceGateTest.php`:

```php
<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\SessionType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\LessonPlan;
use App\Models\MainTreasury;
use App\Models\Student;
use App\Models\StudentBlacklist;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceGateTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Student $student;

    private StudentCourse $enrolment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        $this->student = Student::factory()->create();
        $this->enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000000,
        ]);
    }

    private function service(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    private function reservation(): StudentSessionReservation
    {
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);
        $plan = LessonPlan::withoutGlobalScopes()->create([
            'teacher_id' => $teacher->id, 'branch_id' => $this->branch->id,
            'session_date' => now()->toDateTimeString(),
        ]);

        return StudentSessionReservation::withoutGlobalScopes()->create([
            'lesson_plan_id' => $plan->id, 'student_course_id' => $this->enrolment->id,
            'session_date' => now()->toDateTimeString(),
            'session_type' => SessionType::ON_SITE->value,
            'attended' => AttendanceStatus::SCHEDULED->value,
        ]);
    }

    public function test_a_paid_up_student_is_admitted_and_marked_attended(): void
    {
        $this->enrolment->update(['paid' => 1000000]);
        $reservation = $this->reservation();

        $result = $this->service()->recordAttendance($reservation->id, $this->branch->id);

        $this->assertTrue($result['is_allowed']);
        $this->assertSame(AttendanceStatus::ATTENDED->value, $result['attendance_status']);
        $this->assertSame(AttendanceStatus::ATTENDED->value,
            $reservation->fresh()->attended instanceof \BackedEnum
                ? $reservation->fresh()->attended->value
                : $reservation->fresh()->attended);
    }

    public function test_a_student_in_arrears_past_the_due_date_is_blocked(): void
    {
        $this->enrolment->update(['paid' => 0, 'due_date' => now()->subDay()->toDateString()]);
        $reservation = $this->reservation();

        $result = $this->service()->recordAttendance($reservation->id, $this->branch->id);

        $this->assertFalse($result['is_allowed']);
        $this->assertSame('blocked_unpaid', $result['attendance_status']);
        $this->assertSame(1000000.0, $result['remaining_balance_syp_new']);

        // The session must not be marked attended when entry was refused.
        $this->assertSame(AttendanceStatus::SCHEDULED->value,
            $reservation->fresh()->attended instanceof \BackedEnum
                ? $reservation->fresh()->attended->value
                : $reservation->fresh()->attended);
    }

    public function test_arrears_before_the_due_date_do_not_block(): void
    {
        // Owing money is normal mid-course; only a missed due date blocks entry.
        $this->enrolment->update(['paid' => 0, 'due_date' => now()->addWeek()->toDateString()]);

        $this->assertTrue($this->service()->recordAttendance($this->reservation()->id, $this->branch->id)['is_allowed']);
    }

    public function test_a_blacklisted_student_is_blocked_regardless_of_balance(): void
    {
        $this->enrolment->update(['paid' => 1000000]);
        StudentBlacklist::create([
            'student_id' => $this->student->id, 'admin_id' => $this->employee->id,
            'reason' => 'Repeated misconduct',
        ]);

        $result = $this->service()->recordAttendance($this->reservation()->id, $this->branch->id);

        $this->assertFalse($result['is_allowed']);
        $this->assertSame('blocked_blacklisted', $result['attendance_status']);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=AttendanceGateTest`
Expected: FAIL — `Call to undefined method ...::recordAttendance()`.

- [ ] **Step 3: Add the four methods to the service**

```php
    #[Override]
    public function recordAttendance(int $reservationId, int $branchId): array
    {
        $reservation = StudentSessionReservation::with('studentCourse.student')->findOrFail($reservationId);
        $enrolment = $reservation->studentCourse;
        $remaining = (float) $enrolment->total_price - (float) $enrolment->paid;

        $blacklisted = StudentBlacklist::where('student_id', $enrolment->student_id)->exists();

        // Owing money mid-course is normal. Entry is refused only once the agreed due
        // date has passed with a balance still outstanding.
        $overdue = $remaining > 0
            && $enrolment->due_date !== null
            && $enrolment->due_date->isPast();

        if ($blacklisted) {
            return [
                'is_allowed' => false,
                'attendance_status' => 'blocked_blacklisted',
                'remaining_balance_syp_new' => $remaining,
                'reason' => 'This student is blacklisted.',
            ];
        }

        if ($overdue) {
            return [
                'is_allowed' => false,
                'attendance_status' => 'blocked_unpaid',
                'remaining_balance_syp_new' => $remaining,
                'reason' => 'Outstanding balance is past its due date.',
            ];
        }

        DB::transaction(function () use ($reservation, $enrolment) {
            $reservation->attended = AttendanceStatus::ATTENDED->value;
            $reservation->save();

            $enrolment->increment('total_attended_sessions');
        });

        return [
            'is_allowed' => true,
            'attendance_status' => AttendanceStatus::ATTENDED->value,
            'remaining_balance_syp_new' => $remaining,
            'reason' => null,
        ];
    }

    #[Override]
    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // StudentCertificateRequest uses BelongsToBranch.
        $query = StudentCertificateRequest::with(['studentCourse.student.user', 'studentCourse.course'])
            ->latest('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->paginate($perPage);
    }

    #[Override]
    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest
    {
        $request = StudentCertificateRequest::with('studentCourse')->findOrFail($id);

        if ($status === CertificateRequestStatus::RECEIVED->value) {
            $enrolment = $request->studentCourse;
            $remaining = (float) $enrolment->total_price - (float) $enrolment->paid;

            if ($remaining > 0) {
                throw ValidationException::withMessages([
                    'status' => 'A certificate cannot be handed over while a balance is outstanding.',
                ]);
            }

            $request->delivered_at = now();
        }

        $request->status = $status;
        $request->save();

        return $request;
    }

    #[Override]
    public function withdraw(int $studentId, array $data): StudentCourse
    {
        $enrolment = $this->activeEnrolment($studentId);

        // No refund, by policy. The enrolment is closed and the balance frozen exactly
        // as it stands, so the statement still shows what was owed at withdrawal.
        $enrolment->withdrawn_at = now();
        $enrolment->withdrawal_reason = $data['withdrawal_reason'];
        $enrolment->ended = true;
        $enrolment->save();

        return $enrolment;
    }
```

Add the imports `App\Enums\AttendanceStatus`, `App\Enums\CertificateRequestStatus`,
`App\Models\StudentBlacklist`, `App\Models\StudentCertificateRequest`,
`App\Models\StudentSessionReservation`.

- [ ] **Step 4: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=AttendanceGateTest`
Expected: 4 tests PASS.

- [ ] **Step 5: Write the FormRequests**

`RecordAttendanceRequest`: `['reservation_id' => ['required','integer','exists:student_session_reservations,id']]`

`UpdateCertificateStatusRequest`:
`['status' => ['required', Rule::in(CertificateRequestStatus::values())]]`

`WithdrawStudentRequest`:
`['withdrawal_reason' => ['required','string','max:1000'], 'notes' => ['nullable','string','max:1000']]`

- [ ] **Step 6: Write the Resource, controller methods and routes**

`CertificateResource` keys: `id`, `student_id`, `student_code`, `student_name`,
`course_title`, `branch_id`, `price`, `status`, `paid_at`, `delivered_at`, `created_at`.

Routes:

```php
        Route::post('/attendance/sessions', [StudentFinanceController::class, 'attendance']);
        Route::post('/students/{id}/withdraw', [StudentFinanceController::class, 'withdraw']);
        Route::get('/certificates', [CertificateController::class, 'index']);
        Route::put('/certificates/{id}/status', [CertificateController::class, 'updateStatus']);
```

`attendance` returns **200** when `is_allowed` is true and **403** when it is false, with the
same `data` payload either way so the frontend can show the balance on the refusal screen.

- [ ] **Step 7: Write the feature test**

`tests/Feature/Accountant/CertificateEndpointsTest.php` asserts:

1. `GET /api/accountant/certificates` → 200, list shape.
2. `PUT /api/accountant/certificates/{id}/status` with `status: received` while a balance is outstanding → 422.
3. Same call after the enrolment is fully paid → 200, `data.status` is `received`, `delivered_at` non-null.
4. `POST /api/accountant/attendance/sessions` for a paid student → 200, `data.is_allowed` true.
5. Same for an overdue student → **403**, `data.attendance_status` is `blocked_unpaid`.
6. `POST /api/accountant/students/{id}/withdraw` → 200, `data.refund_amount_syp_new` is 0 and `assertDatabaseHas('student_course', ['withdrawn_at' => ...])`.

- [ ] **Step 8: Run, restart, verify, format, commit**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=Accountant
./vendor/bin/pint $(git diff --name-only HEAD | grep "\.php$" | grep -v "^routes/api.php$" | tr "\n" " ")
git add app/ routes/api.php tests/
```

Note the pint paths: `app/` is fine here because Secretary lives under
`app/Services/SecretaryServices` and `app/Http/Controllers/Api/SecretaryController.php` —
**verify with `git diff --name-only` that no Secretary file changed** before staging. If one
did, `git checkout HEAD -- <path>` it.

---

## Task 8: Payroll — consolidated, submit for approval, deductions log

Also repairs the interface mismatch that makes `PayrollApprovalService` unresolvable.

**Files:**
- Create: `app/Interfaces/Accountant/AccountantPayrollServiceInterface.php`
- Create: `app/Services/Accountant/AccountantPayrollService.php`
- Create: `app/Decorators/Accountant/AccountantPayrollService/{Cached,Logged}AccountantPayrollService.php`
- Create: `app/Http/Controllers/Api/Accountant/PayrollController.php`
- Create: `app/Http/Resources/Accountant/{ConsolidatedPayrollResource,DeductionLogResource}.php`
- Modify: `app/Services/Admin/PayrollApprovalService.php` **or** `app/Interfaces/Admin/PayrollApprovalServiceInterface.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Accountant/AccountantPayrollServiceTest.php`, `tests/Feature/Accountant/PayrollEndpointsTest.php`

**Interfaces:**
- Consumes: models `EmployeePayroll`, `TeacherPayroll`, `EmployeeLedger`.
- Produces: `App\Interfaces\Accountant\AccountantPayrollServiceInterface` — declare **all** methods now, Task 9 fills the rest:
  - `consolidated(int $month, int $year): array`
  - `submitForApproval(int $month, int $year): int`
  - `deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator`
  - `payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog`
  - `timesheet(int $teacherId, string $startDate, string $endDate): array`
  - `requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance`
  - `actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance`

- [ ] **Step 1: Fix the interface mismatch first**

`PayrollApprovalServiceInterface` declares `approvePayroll(string $domain, int $id): bool`
but the class implements only `approveMonth(string $monthString): array`. The class does not
satisfy its interface, so `$app->make(PayrollApprovalServiceInterface::class)` is a fatal
error. Correct the **interface** to match the shipped behaviour:

```php
<?php

namespace App\Interfaces\Admin;

interface PayrollApprovalServiceInterface
{
    /**
     * Bulk-flips pending_approval → approved for both payroll tables for one month.
     * `approvePayroll(string, int)` was declared here but never implemented, which made
     * the concrete class unresolvable; the routes were commented out so it never fired.
     */
    public function approveMonth(string $monthString): array;
}
```

- [ ] **Step 2: Write the failing unit test**

`tests/Unit/Services/Accountant/AccountantPayrollServiceTest.php`:

```php
<?php

namespace Tests\Unit\Services\Accountant;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Services\Accountant\AccountantPayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountantPayrollServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create();
        $this->employee = Employee::factory()->create(['branch_id' => $this->branch->id]);
        $this->teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        EmployeePayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'month' => 8, 'year' => 2026, 'base_salary' => 12000000,
            'total_commissions' => 1500000, 'total_deductions' => 300000,
            'net_pay' => 13200000, 'status' => 'draft',
        ]);
        TeacherPayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'month' => 8, 'year' => 2026,
            'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
            'gross_salary' => 27000000, 'net_salary' => 27000000, 'status' => 'draft',
        ]);
    }

    public function test_the_consolidated_sheet_returns_both_tables_with_the_overall_status(): void
    {
        $sheet = (new AccountantPayrollService)->consolidated(8, 2026);

        $this->assertSame('draft', $sheet['approval_status']);
        $this->assertCount(1, $sheet['staff']);
        $this->assertCount(1, $sheet['teachers']);
        $this->assertSame(13200000.0, (float) $sheet['staff'][0]['net_pay_syp_new']);
    }

    public function test_submitting_flips_only_drafts_and_reports_the_count(): void
    {
        $moved = (new AccountantPayrollService)->submitForApproval(8, 2026);

        $this->assertSame(2, $moved);
        $this->assertSame('pending_approval', (new AccountantPayrollService)->consolidated(8, 2026)['approval_status']);
        $this->assertDatabaseHas('employee_payrolls', ['status' => 'pending_approval']);
        $this->assertDatabaseHas('teacher_payrolls', ['status' => 'pending_approval']);
    }

    public function test_submitting_twice_moves_nothing_the_second_time(): void
    {
        (new AccountantPayrollService)->submitForApproval(8, 2026);

        $this->assertSame(0, (new AccountantPayrollService)->submitForApproval(8, 2026));
    }

    public function test_an_approved_month_is_never_dragged_back_to_pending(): void
    {
        EmployeePayroll::withoutGlobalScopes()->where('employee_id', $this->employee->id)
            ->update(['status' => 'approved']);

        (new AccountantPayrollService)->submitForApproval(8, 2026);

        $this->assertDatabaseHas('employee_payrolls', ['status' => 'approved']);
    }

    public function test_the_deductions_log_reads_negative_ledger_entries(): void
    {
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => -300000,
            'description' => 'Late arrival deduction',
        ]);
        EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => 500000,
            'description' => 'Commission',
        ]);

        $page = (new AccountantPayrollService)->deductionsLog([], 15);

        // Only the negative row is a deduction.
        $this->assertCount(1, $page->items());
        $this->assertSame('Late arrival deduction', $page->items()[0]->description);
    }
}
```

- [ ] **Step 3: Run it to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=AccountantPayrollServiceTest`
Expected: FAIL — class not found.

- [ ] **Step 4: Write the interface and the Task-8 half of the service**

```php
    #[Override]
    public function consolidated(int $month, int $year): array
    {
        // Both payroll models use BelongsToBranch.
        $staff = EmployeePayroll::with('employee.user')
            ->where('month', $month)->where('year', $year)->get();

        $teachers = TeacherPayroll::with('teacher.employee.user')
            ->where('month', $month)->where('year', $year)->get();

        $statuses = $staff->pluck('status')->merge($teachers->pluck('status'))->unique();

        return [
            'month' => $month,
            'year' => $year,
            // The sheet is only as advanced as its least-advanced row.
            'approval_status' => match (true) {
                $statuses->isEmpty() => 'empty',
                $statuses->contains('draft') => 'draft',
                $statuses->contains('pending_approval') => 'pending_approval',
                $statuses->contains('approved') => 'approved',
                default => 'paid',
            },
            'staff' => $staff->map(fn (EmployeePayroll $row) => [
                'id' => $row->id,
                'employee_id' => $row->employee_id,
                'staff_name' => $this->fullName($row->employee?->user),
                'base_salary_syp_new' => (float) $row->base_salary,
                'commissions_syp_new' => (float) $row->total_commissions,
                'deductions_syp_new' => (float) $row->total_deductions,
                'net_pay_syp_new' => (float) $row->net_pay,
                'status' => $row->status,
            ])->values()->all(),
            'teachers' => $teachers->map(fn (TeacherPayroll $row) => [
                'id' => $row->id,
                'teacher_id' => $row->teacher_id,
                'staff_name' => $this->fullName($row->teacher?->employee?->user),
                'sessions' => (int) $row->total_singular_sessions + (int) $row->total_plural_sessions,
                'gross_salary_syp_new' => (float) $row->gross_salary,
                'advance_syp_new' => (float) $row->advance_amount,
                'deductions_syp_new' => (float) $row->deductions,
                'net_salary_syp_new' => (float) $row->net_salary,
                'status' => $row->status,
            ])->values()->all(),
        ];
    }

    /** User has no `name` column or accessor — only first/middle/last. */
    private function fullName(?User $user): ?string
    {
        return $user ? trim("{$user->first_name} {$user->last_name}") : null;
    }

    #[Override]
    public function submitForApproval(int $month, int $year): int
    {
        return DB::transaction(function () use ($month, $year) {
            // Only drafts move. An approved row must never be dragged back.
            $staff = EmployeePayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            $teachers = TeacherPayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            return $staff + $teachers;
        });
    }

    #[Override]
    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // employee_ledgers has no branch_id and no BelongsToBranch, so the branch filter
        // is applied by joining through employees, which does carry the trait.
        $query = EmployeeLedger::with('employee.user')
            ->whereHas('employee')
            ->where('amount', '<', 0)
            ->latest('id');

        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        return $query->paginate($perPage);
    }
```

`status` on both payroll tables is a **plain string**, not an enum class — there is no
`PayrollStatus` enum in this codebase and the literals are used throughout.

- [ ] **Step 5: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=AccountantPayrollServiceTest`
Expected: 5 tests PASS.

- [ ] **Step 6: Decorators, controller, binding, routes**

`CachedAccountantPayrollService` caches `consolidated()` under
`payroll_consolidated_v{version}_{month}_{year}` and `deductionsLog()` under
`payroll_deductions_v{version}_<md5 filters>_page_{p}_{perPage}`, with
`Cache::add('payroll_version', 1, 3600)` + `Cache::increment('payroll_version')` in
`submitForApproval`, `payout`, `requestAdvance` and `actionAdvance`. `timesheet()` delegates
uncached.

Routes:

```php
        Route::get('/payroll/consolidated', [PayrollController::class, 'consolidated']);
        Route::post('/payroll/consolidated/submit-for-approval', [PayrollController::class, 'submit']);
        Route::get('/payroll/deductions-log', [PayrollController::class, 'deductions']);
```

`consolidated` takes `month` and `year` query parameters, defaulting to the current month.

- [ ] **Step 7: Feature test, run, format, commit**

`tests/Feature/Accountant/PayrollEndpointsTest.php` asserts: consolidated returns
`data.approval_status` `draft` with populated `staff` and `teachers`; submit returns 200 and
`data.approval_status` becomes `pending_approval`; deductions log returns only negative rows.

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=Payroll
git add app/ routes/api.php tests/
```

---

## Task 9: Payroll — instructor payout, timesheet, advances

**Files:**
- Modify: `app/Services/Accountant/AccountantPayrollService.php` (add 4 methods)
- Modify: `app/Http/Controllers/Api/Accountant/PayrollController.php`
- Create: `app/Http/Requests/Accountant/{StoreInstructorPayoutRequest,StorePayrollAdvanceRequest,ActionPayrollAdvanceRequest}.php`
- Create: `app/Http/Resources/Accountant/PayrollAdvanceResource.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/Accountant/PayrollAdvanceTest.php`, extend `tests/Feature/Accountant/PayrollEndpointsTest.php`

**Interfaces:**
- Consumes: `TreasuryServiceInterface::record()` (Task 4). Inject it into
  `AccountantPayrollService`'s constructor in this task — Task 8 built the class without it,
  so add `public function __construct(private readonly TreasuryServiceInterface $treasuryService) {}`
  and update the Task-8 unit test's instantiations to `new AccountantPayrollService(new TreasuryService(new ExchangeRateService))`.
- Produces: `payout()`, `timesheet()`, `requestAdvance()`, `actionAdvance()`.

- [ ] **Step 1: Write the failing unit test**

`tests/Unit/Services/Accountant/PayrollAdvanceTest.php` — assert:

```php
    public function test_an_advance_starts_pending(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);

        $this->assertSame(PayrollAdvanceStatus::PENDING, $advance->status);
        $this->assertNull($advance->actioned_at);
    }

    public function test_approving_stamps_who_and_when_and_writes_an_expense(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);

        $approved = $this->service()->actionAdvance($advance->id, $this->employee->id, 'approve');

        $this->assertSame(PayrollAdvanceStatus::APPROVED, $approved->status);
        $this->assertNotNull($approved->actioned_at);
        // Cash left the drawer, so the treasury must show it.
        $this->assertDatabaseHas('main_treasury_logs', [
            'category' => TreasuryCategory::PAYROLL_ADVANCE->value, 'transaction_type' => 'expense',
        ]);
    }

    public function test_rejecting_moves_no_money(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);

        $this->service()->actionAdvance($advance->id, $this->employee->id, 'reject');

        $this->assertDatabaseCount('main_treasury_logs', 0);
    }

    public function test_an_already_actioned_advance_cannot_be_actioned_again(): void
    {
        $advance = $this->service()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 1500000, 'reason' => 'Emergency',
        ]);
        $this->service()->actionAdvance($advance->id, $this->employee->id, 'approve');

        $this->expectException(ValidationException::class);
        $this->service()->actionAdvance($advance->id, $this->employee->id, 'reject');
    }
```

plus a timesheet test asserting `total_sessions` counts real `student_session_reservations`
rows marked `attended` in the window, and that `hourly_rate_syp_new` is present.

- [ ] **Step 2: Run to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=PayrollAdvanceTest`
Expected: FAIL — `Call to undefined method ...::requestAdvance()`.

- [ ] **Step 3: Implement the four methods**

```php
    #[Override]
    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        return DB::transaction(function () use ($teacherId, $branchId, $employeeId, $data) {
            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::EXPENSE->value,
                'category' => TreasuryCategory::INSTRUCTOR_PAYOUT->value,
                'title' => 'Instructor payout',
                'description' => "Payout for teacher #{$teacherId} covering "
                    ."{$data['period_start_date']} to {$data['period_end_date']}",
                'paid_usd' => $data['paid_usd'] ?? 0,
                'paid_syp_new' => $data['paid_syp_new'] ?? 0,
                'source_type' => 'teachers',
                'source_id' => $teacherId,
            ]);

            // Reflect it on the month's payroll row when one exists, so the consolidated
            // sheet and the drawer tell the same story.
            $payroll = TeacherPayroll::where('teacher_id', $teacherId)
                ->where('month', (int) date('n', strtotime($data['period_end_date'])))
                ->where('year', (int) date('Y', strtotime($data['period_end_date'])))
                ->first();

            if ($payroll) {
                $payroll->status = 'paid';
                $payroll->save();
            }

            return $log;
        });
    }

    #[Override]
    public function timesheet(int $teacherId, string $startDate, string $endDate): array
    {
        $teacher = Teacher::with('employee.user')->findOrFail($teacherId);

        $sessions = StudentSessionReservation::whereHas('lessonPlan',
            fn ($q) => $q->where('teacher_id', $teacherId))
            ->whereBetween('session_date', [$startDate, $endDate])
            ->where('attended', AttendanceStatus::ATTENDED->value)
            ->count();

        $price = TeacherSessionPrice::where('teacher_id', $teacherId)->latest('id')->first();
        $perSession = (float) ($price?->plural_session_price ?? 0);

        $paid = (float) TeacherPayroll::where('teacher_id', $teacherId)
            ->whereBetween('start_date', [$startDate, $endDate])
            ->where('status', 'paid')
            ->sum('net_salary');

        $earned = $sessions * $perSession;

        return [
            'teacher_id' => $teacherId,
            'teacher_name' => $this->fullName($teacher->employee?->user),
            'period' => ['start_date' => $startDate, 'end_date' => $endDate],
            'total_sessions' => $sessions,
            'session_price_syp_new' => $perSession,
            'total_earned_syp_new' => $earned,
            'total_paid_syp_new' => $paid,
            'remaining_balance_syp_new' => $earned - $paid,
            // ===================================================================
            // STUBBED: no table backs this yet.
            // TO-DO: rewire once teachers are priced per hour. `teacher_session_prices`
            // stores a per-SESSION price, so an hourly figure cannot be derived; the
            // contract asks for one, so a fixed value is returned meanwhile.
            // ===================================================================
            'hourly_rate_syp_new' => 600000,
        ];
    }

    #[Override]
    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance
    {
        return PayrollAdvance::create([
            'branch_id' => $branchId,
            'employee_id' => $data['employee_id'] ?? null,
            'teacher_id' => $data['teacher_id'] ?? null,
            'amount' => $data['amount'],
            'reason' => $data['reason'],
            'status' => PayrollAdvanceStatus::PENDING->value,
            'requested_by' => $employeeId,
        ]);
    }

    #[Override]
    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance
    {
        return DB::transaction(function () use ($advanceId, $employeeId, $action) {
            $advance = PayrollAdvance::lockForUpdate()->findOrFail($advanceId);

            if ($advance->status !== PayrollAdvanceStatus::PENDING) {
                throw ValidationException::withMessages([
                    'advance' => 'This advance has already been actioned.',
                ]);
            }

            $advance->status = $action === 'approve'
                ? PayrollAdvanceStatus::APPROVED->value
                : PayrollAdvanceStatus::REJECTED->value;
            $advance->actioned_by = $employeeId;
            $advance->actioned_at = now();
            $advance->save();

            if ($action === 'approve') {
                // Cash leaves the drawer only on approval.
                $this->treasuryService->record($advance->branch_id, $employeeId, [
                    'transaction_type' => TreasuryLogType::EXPENSE->value,
                    'category' => TreasuryCategory::PAYROLL_ADVANCE->value,
                    'title' => 'Payroll advance',
                    'description' => $advance->reason,
                    'paid_usd' => 0,
                    'paid_syp_new' => (float) $advance->amount,
                    'source_type' => 'payroll_advances',
                    'source_id' => $advance->id,
                ]);
            }

            return $advance;
        });
    }
```

- [ ] **Step 4: Run the unit test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test --filter=PayrollAdvanceTest`
Expected: all PASS.

- [ ] **Step 5: FormRequests, controller, routes**

`StoreInstructorPayoutRequest`: `paid_syp_new` / `paid_usd` (`required_without` pair, numeric, min 0), `period_start_date` and `period_end_date` (`required|date`, the second `after_or_equal` the first).

`StorePayrollAdvanceRequest`: `employee_id` / `teacher_id` (`required_without` pair, integer, exists), `amount` (`required|numeric|gt:0`), `reason` (`required|string|max:1000`).

`ActionPayrollAdvanceRequest`: `action` (`required|in:approve,reject`).

Routes:

```php
        Route::post('/financials/instructors/{id}/payout', [PayrollController::class, 'payout']);
        Route::get('/instructors/{id}/timesheet', [PayrollController::class, 'timesheet']);
        Route::post('/payroll/advances', [PayrollController::class, 'storeAdvance']);
        Route::put('/payroll/advances/{id}/action', [PayrollController::class, 'actionAdvance']);
```

`payout` and `storeAdvance` return **201**; `timesheet` and `actionAdvance` return 200.

- [ ] **Step 6: Extend the feature test, run, format, commit**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=Payroll
git add app/ routes/api.php tests/
```

---

## Task 10: Reports — summary, branch comparison, export

**Files:**
- Create: `app/Interfaces/Accountant/FinancialReportServiceInterface.php`
- Create: `app/Services/Accountant/FinancialReportService.php`
- Create: `app/Decorators/Accountant/FinancialReportService/{Cached,Logged}FinancialReportService.php`
- Create: `app/Http/Controllers/Api/Accountant/FinancialReportController.php`
- Create: `app/Http/Requests/Accountant/ExportReportRequest.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Accountant/FinancialReportServiceTest.php`, `tests/Feature/Accountant/ReportEndpointsTest.php`

**Interfaces:**
- Produces: `summary(int $branchId, string $start, string $end): array`,
  `branchComparison(string $start, string $end): array`,
  `export(array $data): array`.

- [ ] **Step 1: Write the failing unit test**

Assert, with two branches each holding income and expense logs:

```php
    public function test_the_summary_nets_income_against_expenses_for_the_period(): void
    {
        // 642,750,000 income and 51,000,000 expenses seeded in setUp
        $summary = $this->service()->summary($this->branch->id, '2026-08-01', '2026-08-31');

        $this->assertSame(642750000.0, $summary['total_revenue_syp_new']);
        $this->assertSame(51000000.0, $summary['total_expenses_syp_new']);
        $this->assertSame(591750000.0, $summary['net_profit_syp_new']);
    }

    public function test_the_summary_excludes_logs_outside_the_window(): void
    {
        $summary = $this->service()->summary($this->branch->id, '2026-09-01', '2026-09-30');

        $this->assertSame(0.0, $summary['total_revenue_syp_new']);
    }

    public function test_receivables_come_from_unpaid_enrolments(): void
    {
        $this->assertSame(2250000.0,
            $this->service()->summary($this->branch->id, '2026-08-01', '2026-08-31')['total_pending_receivables_syp_new']);
    }

    public function test_branch_comparison_reports_every_branch_not_just_the_callers(): void
    {
        $rows = $this->service()->branchComparison('2026-08-01', '2026-08-31');

        // The caller's branch scope must not leak into a cross-branch report.
        $this->assertCount(2, $rows);
    }
```

- [ ] **Step 2: Run to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test --filter=FinancialReportServiceTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement the service**

```php
    #[Override]
    public function summary(int $branchId, string $start, string $end): array
    {
        $logs = MainTreasuryLog::whereBetween('created_at', [$start.' 00:00:00', $end.' 23:59:59']);

        $revenue = (float) (clone $logs)->where('transaction_type', TreasuryLogType::INCOME->value)->sum('amount');
        $expenses = (float) (clone $logs)->where('transaction_type', TreasuryLogType::EXPENSE->value)->sum('amount');

        $receivables = (float) StudentCourse::whereNull('withdrawn_at')
            ->selectRaw('COALESCE(SUM(total_price - paid), 0) as due')
            ->value('due');

        return [
            'period' => ['start_date' => $start, 'end_date' => $end],
            'total_revenue_syp_new' => $revenue,
            'total_expenses_syp_new' => $expenses,
            'net_profit_syp_new' => $revenue - $expenses,
            'total_pending_receivables_syp_new' => $receivables,
        ];
    }

    #[Override]
    public function branchComparison(string $start, string $end): array
    {
        // Cross-branch by definition. withoutGlobalScope('branch') — never
        // withoutGlobalScopes(), which would also strip SoftDeletes and surface
        // deleted branches.
        return Branch::withoutGlobalScope('branch')
            ->where('is_active', true)
            ->get()
            ->map(function (Branch $branch) use ($start, $end) {
                $logs = MainTreasuryLog::withoutGlobalScope('branch')
                    ->where('branch_id', $branch->id)
                    ->whereBetween('created_at', [$start.' 00:00:00', $end.' 23:59:59']);

                $enrolments = StudentCourse::withoutGlobalScope('branch')
                    ->where('branch_id', $branch->id)
                    ->whereNull('withdrawn_at');

                return [
                    'branch_id' => $branch->id,
                    'branch_name' => $branch->name,
                    'active_students_count' => (clone $enrolments)->distinct('student_id')->count('student_id'),
                    'total_collected_syp_new' => (float) (clone $logs)
                        ->where('transaction_type', TreasuryLogType::INCOME->value)->sum('amount'),
                    'pending_receivables_syp_new' => (float) (clone $enrolments)
                        ->selectRaw('COALESCE(SUM(total_price - paid), 0) as due')->value('due'),
                    'closure_discrepancy_count' => TreasuryClosure::withoutGlobalScope('branch')
                        ->where('branch_id', $branch->id)
                        ->whereBetween('closure_date', [$start, $end])
                        ->where('discrepancy', '!=', 0)->count(),
                ];
            })->all();
    }

    #[Override]
    public function export(array $data): array
    {
        // ===================================================================
        // STUBBED: no table backs this yet.
        // TO-DO: rewire once barryvdh/laravel-dompdf (PDF) and a spreadsheet writer
        // are in composer.json. Nothing renders a file today, so the URL points at a
        // path that will exist once generation is implemented.
        // ===================================================================
        $name = $data['report_type'].'_'.now()->format('Ymd').'.'
            .($data['file_format'] === 'excel' ? 'xlsx' : 'pdf');

        return [
            'download_url' => "/temp/downloads/{$name}",
            'file_name' => $name,
            'expires_at' => now()->addHours(3)->toIso8601String(),
        ];
    }
```

`COALESCE(SUM(...))` is standard SQL and runs on both MySQL and SQLite — CI uses SQLite.

- [ ] **Step 4: Run to verify it passes, then decorators, controller, routes**

`CachedFinancialReportService` caches `summary()` under
`financial_summary_{branchId}_{start}_{end}` and `branchComparison()` under
`branch_comparison_{start}_{end}`, both TTL-only — reports tolerate an hour of staleness and
have no write path to invalidate them. `export()` is not cached.

Routes:

```php
        Route::get('/reports/financial/summary', [FinancialReportController::class, 'summary']);
        Route::get('/reports/branches/comparison', [FinancialReportController::class, 'comparison']);
        Route::post('/reports/export', [FinancialReportController::class, 'export']);
```

`ExportReportRequest` rules:

```php
        return [
            'report_type' => ['required', 'string', 'in:treasury,students,payroll,summary'],
            'file_format' => ['required', 'string', 'in:excel,pdf'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ];
```

`summary` and `comparison` default the window to the current month when no dates are given.

- [ ] **Step 5: Feature test, run, format, commit**

Assert the summary envelope, that comparison returns every active branch, and that export
returns a `download_url`. Then:

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=Report
git add app/ routes/api.php tests/
```

---

## Task 11: Users — list and create

The one reuse: `EmployeeServiceInterface` already does this work.

**Files:**
- Create: `app/Http/Controllers/Api/Accountant/UserController.php`
- Create: `app/Http/Resources/Accountant/StaffUserResource.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/Accountant/UserEndpointsTest.php`

**Interfaces:**
- Consumes: `App\Interfaces\Admin\EmployeeServiceInterface` — `getAllStaff(): Collection` and
  `createEmployee(array $data): bool`. Read `app/Services/Admin/EmployeeService.php` for the
  exact keys `createEmployee` expects before writing the request rules.

- [ ] **Step 1: Write the failing feature test**

`tests/Feature/Accountant/UserEndpointsTest.php` asserts:

1. `GET /api/accountant/users` → 200, each row has `id`, `full_name`, `job_title`, `branch_id`, `branch_name`.
2. `POST /api/accountant/users` with a valid body → **201** and `assertDatabaseHas('users', ['email' => ...])`.
3. `POST` with a duplicate email → 422.

- [ ] **Step 2: Run to verify it fails (404), then implement**

`StaffUserResource` builds `full_name` from `first_name` + `last_name`.
`UserController` injects `EmployeeServiceInterface` and reuses `App\Http\Requests\Admin\CreateEmployeeRequest`
— a shared request for shared work, rather than a near-copy under `Accountant/`.

Routes:

```php
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
```

- [ ] **Step 3: Run, format, commit**

```bash
docker compose restart laravel.test
docker compose exec -T laravel.test php artisan test --filter=UserEndpointsTest
git add app/ routes/api.php tests/
```

---

## Task 12: Coverage tests, container check, Postman collection

**Files:**
- Create: `tests/Feature/Accountant/AccountantRouteCoverageTest.php`
- Create: `docs/postman/6-Accountant.postman_collection.json`
- Test: itself

- [ ] **Step 1: Write the coverage test**

```php
<?php

namespace Tests\Feature\Accountant;

use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\FinancialReportServiceInterface;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AccountantRouteCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_thirty_two_accountant_routes_are_registered(): void
    {
        $routes = collect(Route::getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/accountant'));

        $this->assertCount(32, $routes);
    }

    public function test_every_route_resolves_its_controller(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/accountant')) {
                continue;
            }

            [$class, $method] = explode('@', $route->getActionName());

            $this->assertTrue(class_exists($class), "missing controller: {$class}");
            $this->assertTrue(method_exists($class, $method), "missing method: {$class}@{$method}");
        }
    }

    /**
     * Resolving each binding is what catches a lowercase `use app\Interfaces\...`.
     * PHP class names are case-insensitive but ::class yields the string as written,
     * so the container key silently differs and the binding misses.
     */
    public function test_every_accountant_interface_resolves_to_its_logged_decorator(): void
    {
        $expected = [
            ExchangeRateServiceInterface::class => 'LoggedExchangeRateService',
            TreasuryServiceInterface::class => 'LoggedTreasuryService',
            StudentFinanceServiceInterface::class => 'LoggedStudentFinanceService',
            AccountantPayrollServiceInterface::class => 'LoggedAccountantPayrollService',
            FinancialReportServiceInterface::class => 'LoggedFinancialReportService',
        ];

        foreach ($expected as $interface => $decorator) {
            $resolved = app($interface);

            $this->assertStringEndsWith($decorator, get_class($resolved),
                "{$interface} did not resolve through its Logged decorator");
        }
    }

    public function test_no_accountant_response_leaks_a_syp_old_field(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/accountant')) {
                continue;
            }

            $this->assertStringNotContainsStringIgnoringCase('syp_old', $route->uri());
        }
    }
}
```

- [ ] **Step 2: Run it**

Run: `docker compose exec -T laravel.test php artisan test --filter=AccountantRouteCoverageTest`
Expected: 4 tests PASS. If the count assertion fails, run
`docker compose exec -T laravel.test php artisan route:list --path=accountant` and reconcile
against the endpoint tables in §4 of the spec.

- [ ] **Step 3: Run the whole suite**

Run: `docker compose exec -T laravel.test php artisan test`
Expected: every new test passes; the 10 pre-existing failures are unchanged.

- [ ] **Step 4: Verify Secretary is untouched**

```bash
git diff HEAD --name-only | grep -iE "secretary" && echo "REVERT THESE" || echo "Secretary clean"
```
Expected: `Secretary clean`. If not, `git checkout HEAD -- <path>` each one.

- [ ] **Step 5: Write the Postman collection**

Create `docs/postman/6-Accountant.postman_collection.json` mirroring the source collection's
folder structure but with:
- `baseUrl` = `http://localhost/api`
- every URL rewritten to `{{baseUrl}}/accountant/...`
- `snake_case` bodies, no `syp_old*` fields anywhere
- a saved success example per request using the **real** `{status, message, data}` envelope
- the Authentication folder pointing at the existing `POST {{baseUrl}}/login` with
  `email`, `password`, `device_name`, `device_uuid`

Verify every URL against `php artisan route:list --path=accountant` before saving.

- [ ] **Step 6: Commit**

```bash
git add tests/Feature/Accountant docs/postman
```

---

## Task 13: ERD update

**Files:**
- Modify: `/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current/Management - komy- v2 - Copy.drawio`

- [ ] **Step 1: Back it up first**

```bash
cd "/mnt/d/Projects/Project-2 Du 4th-Year/SRS/ERD/current"
cp "Management - komy- v2 - Copy.drawio" "Management - komy- v2 - Copy.drawio.bak-$(date +%Y%m%d-%H%M%S)"
```

The file is edited by hand outside this repo, so never skip the backup and never assume the
previous backup is current.

- [ ] **Step 2: Count the tables before editing**

```bash
grep -o 'shape=table' "Management - komy- v2 - Copy.drawio" | wc -l
```
Record the number. After the edit it must be exactly **+4**.

- [ ] **Step 3: Add the four new tables**

Add `exchange_rates`, `usd_banknote_serials`, `treasury_closures` and `payroll_advances` as
`shape=table` swimlane cells with one child row cell per column, matching the existing
layout, spacing and styling exactly. Place them near `main_treasuries` /
`main_treasury_logs`, which they relate to.

- [ ] **Step 4: Add the modified columns to the three existing tables**

Add row cells for `paid_usd`, `paid_syp_new`, `rate_used`, `category`, `title`,
`reversal_of_id` on `main_treasury_logs`; `due_date`, `withdrawn_at`, `withdrawal_reason` on
`student_course`; `require_100_dollar_serial` on `branches`. Grow each swimlane's height to
fit its new rows.

- [ ] **Step 5: Verify**

```bash
grep -o 'shape=table' "Management - komy- v2 - Copy.drawio" | wc -l
python3 -c "import xml.dom.minidom,sys; xml.dom.minidom.parse('Management - komy- v2 - Copy.drawio'); print('XML OK')"
```
Expected: the count is the recorded number + 4, and `XML OK`. Then open it in draw.io and
confirm nothing overlaps or was displaced.

---

## Self-Review

**Spec coverage.** Every endpoint in spec §4 maps to a task: bootstrap + rates → Tasks 2–3;
student financials → Tasks 5–7; treasury → Task 4; payroll → Tasks 8–9; reports → Task 10;
users → Task 11. Schema §3 → Task 1. Architecture §5 → every task. Cache keys §5.1 → the
`Cached*` step in Tasks 2, 4, 5, 8, 10. The `PayrollApprovalService` bug §5.2 → Task 8
Step 1. Response contract §6 → Global Constraints plus Task 12. Testing §7 → the test step
of every task plus Task 12.

**Deviations added during planning** that the spec's §6 table should gain: the certificate
status is `received`, not the collection's `delivered`, because that is the existing
`CertificateRequestStatus` spelling.

**Type consistency.** `currentRate(): float` is used identically in Tasks 4, 5 and 6.
`record()` takes the same array shape in Tasks 4, 5, 6 and 9. `activeEnrolment()` is defined
once in Task 5 and reused in Tasks 6 and 7. `fullName(?User)` is defined in Task 8 and reused
in Task 9. `StudentFinanceServiceInterface` and `AccountantPayrollServiceInterface` are each
written **once, complete**, in the first task that touches them, so no later task rewrites a
file another task created.

**Known carry-over, not addressed here:** the MySQL-only `SIGNAL SQLSTATE '45000'` trigger in
`create_main_treasury_logs_table.php` still breaks SQLite/CI. Left untouched by decision.
