# Admin Library, Finance & Settings — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the 17 remaining Admin endpoints documented in the Postman `1-Admin` collection — Library (5, real), Finance (3, stubbed), Settings (9, real) — following the project's Controller → FormRequest → Interface → Service → Resource layering with a Logged/Cached decorator on every service.

**Architecture:** Each endpoint enters `routes/api.php` inside the existing `auth:sanctum` group, hits a thin controller that validates via a FormRequest and calls an interface. `AppServiceProvider` binds each interface to `Logged(Cached(Base))`. Services own all business logic and DB access and return full models; Resources shape the response to match the Postman contract exactly.

**Tech Stack:** Laravel 10, PHP 8.1+, MySQL (local) / SQLite (CI), Sanctum, Redis, RoadRunner/Octane, PHPUnit 10.

## Global Constraints

- **Never run git commands.** No commit, stage, push, or branch. The user handles all version control. Every task ends with a verification checkpoint instead of a commit.
- **Never modify a file not listed in a task's `Files:` block** without asking the user first.
- Contracts come from Postman workspace **Project 2 (react)**, collection **1-Admin**. The `*-CONTRACT-Success` example is the contract. Never invent an endpoint or field.
- Route names are the Postman request name, camelCased, minus "Copy".
- Identifiers in responses use the table's primary key, not string codes.
- All responses use `{status, message, data}`. Services return full models; Resources trim.
- Financial and inventory values are hardcoded with `TO-DO: until we make the table for (matter)`.
- Authorization is `auth:sanctum` only. No role or permission checks.
- Enums from `App\Enums\*` must be used in FormRequest rules.
- Tests must pass on MySQL and SQLite. No MySQL-only SQL functions.
- Run the full suite with `php artisan test`; a single file with `php artisan test tests/Unit/Services/XTest.php`.

## Decorator Template

Every service is bound as `Logged(Cached(Base))`. The two shapes below are the complete code — later
tasks say "apply the decorator template with key X" and mean exactly this, substituting the service
name, its methods, and the cache key from that task's table row. Nothing else varies.

**Cached, single-object services** (`ProfileService`, `InstituteService`, `WorkingHoursService`):

```php
public function read(int $id): Model
{
    return Cache::remember("prefix_{$id}", 3600, fn () => $this->innerService->read($id));
}

public function write(int $id, array $data): Model
{
    $result = $this->innerService->write($id, $data);
    Cache::forget("prefix_{$id}");     // exactly one key to drop
    return $result;
}
```

**Cached, paginated services with writes** (`PlacementTestService`, `RemovedUserService`):

```php
public function readPage(int $perPage): LengthAwarePaginator
{
    $version = Cache::get('prefix_version', 1);
    $page    = request()->integer('page', 1);

    return Cache::remember("prefix_v{$version}_page_{$page}_{$perPage}", 3600,
        fn () => $this->innerService->readPage($perPage));
}

public function write(...): mixed
{
    $result = $this->innerService->write(...);
    Cache::increment('prefix_version');   // orphans every cached page at once
    return $result;
}
```

`Cache::increment` initialises a missing key, so the version never needs seeding. Cache tags are
**not** an option — `CACHE_DRIVER=file` doesn't support them.

**Logged** (all services, every method):

```php
public function method(...$args): mixed
{
    $start = microtime(true);
    Log::info('[ServiceName] method starting');

    try {
        $result = $this->innerService->method(...$args);
        $ms = round((microtime(true) - $start) * 1000, 2);
        Log::info("[ServiceName] method finished in {$ms}ms");

        return $result;
    } catch (\Exception $e) {
        Log::error('[ServiceName] method FAILED: ' . $e->getMessage());
        throw $e;
    }
}
```

**Binding**, in `AppServiceProvider::register()`:

```php
$this->app->bind(XServiceInterface::class, function ($app) {
    return new LoggedXService(new CachedXService($app->make(XService::class)));
});
```

---

### Task 1: Fix the three approved defects (unblocks everything)

`UserFactory` writes `first_name`/`last_name`, which `User::$fillable` omits — Eloquent drops them and the insert hits `NOT NULL` columns. Every test that creates a user fails until this is fixed.

**Files:**
- Modify: `app/Models/User.php:15-19`
- Modify: `app/Services/EmployeeService.php:17-49`
- Modify: `app/Services/HomePageService.php:51-72`
- Test: `tests/Unit/Services/EmployeeServiceTest.php` (create)
- Test: `tests/Unit/Services/HomePageServiceTest.php` (create)

**Interfaces:**
- Consumes: nothing
- Produces: a working `User` mass-assignment surface (`first_name`, `middle_name`, `last_name`, `email`, `phone_number`, `password`, `is_active`, `profile_image`) that every later task relies on.

- [ ] **Step 1: Write the failing test for EmployeeService**

```php
<?php
namespace Tests\Unit\Services;

use App\Models\{Branch, Employee, Role, User};
use App\Services\EmployeeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class EmployeeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_employee_persists_user_and_employee(): void
    {
        $branch = Branch::factory()->create();
        $admin  = User::factory()->create();
        Employee::create(['user_id' => $admin->id, 'branch_id' => $branch->id]);
        $role = Role::create(['name' => 'Secretary']);
        Auth::login($admin);

        $result = (new EmployeeService())->createEmployee([
            'first_name'   => 'Nour',
            'middle_name'  => 'A',
            'last_name'    => 'Safa',
            'email'        => 'nour@lingo.test',
            'phone_number' => '0999',
            'password'     => 'secret123',
            'role_id'      => $role->id,
        ]);

        $this->assertTrue($result);
        $this->assertDatabaseHas('users', ['email' => 'nour@lingo.test', 'first_name' => 'Nour']);
        $this->assertDatabaseHas('employees', ['branch_id' => $branch->id]);
        $this->assertDatabaseHas('role_user', ['role_id' => $role->id]);
    }
}
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php artisan test tests/Unit/Services/EmployeeServiceTest.php`
Expected: FAIL — no rows written (the closure passed to `DB::beginTransaction()` never executes).

- [ ] **Step 3: Fix `User::$fillable`**

```php
protected $fillable = [
    'first_name', 'middle_name', 'last_name',
    'email', 'phone_number', 'password',
    'is_active', 'profile_image',
];
```

Removes `firstname`, `lastname`, `username` — none of which are columns.

- [ ] **Step 4: Fix `EmployeeService::createEmployee`**

```php
public function createEmployee(array $data): bool
{
    /** @var \App\Models\User $admin */
    $admin = Auth::user();
    $adminBranchId = $admin->employee?->branch_id;

    if (! $adminBranchId) {
        throw new Exception('Unauthorized: Admin is not assigned to a valid branch.');
    }

    DB::transaction(function () use ($data, $adminBranchId) {
        $user = User::create([
            'first_name'   => $data['first_name'],
            'middle_name'  => $data['middle_name'],
            'last_name'    => $data['last_name'],
            'email'        => $data['email'],
            'phone_number' => $data['phone_number'],
            'password'     => $data['password'],   // 'password' => 'hashed' cast handles hashing
        ]);

        $user->roles()->attach($data['role_id']);

        Employee::create([
            'user_id'   => $user->id,
            'branch_id' => $adminBranchId,
        ]);
    });

    return true;
}
```

Three changes: `DB::transaction()` actually runs the closure; the non-existent `user_name` and `role_id` columns are gone (the role goes through the `role_user` pivot); `Hash::make` is dropped because `User::$casts` already declares `'password' => 'hashed'` and double-hashing would break login.

- [ ] **Step 5: Run the test and confirm it passes**

Run: `php artisan test tests/Unit/Services/EmployeeServiceTest.php`
Expected: PASS

- [ ] **Step 6: Write the failing test for HomePageService on SQLite**

```php
<?php
namespace Tests\Unit\Services;

use App\Services\HomePageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomePageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_stats_return_expected_keys(): void
    {
        $stats = (new HomePageService())->getAdminGetHomePageStats();

        $this->assertArrayHasKey('statistics', $stats);
        $this->assertArrayHasKey('total_students', $stats['statistics']);
        $this->assertIsArray($stats['student_registrations']);
    }
}
```

- [ ] **Step 7: Run it against SQLite and confirm it fails**

Run: `DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test tests/Unit/Services/HomePageServiceTest.php`
Expected: FAIL — `no such function: DATE_FORMAT`.

- [ ] **Step 8: Replace the MySQL-only expression**

In `getMonthlyStudentRegistrations`, drop the `DATE_FORMAT` grouping and aggregate in PHP, which is driver-portable:

```php
private function getMonthlyStudentRegistrations(): array
{
    $sixMonthsAgo = Carbon::now()->subMonths(5)->startOfMonth();

    return Course::join('student_course', 'courses.id', '=', 'student_course.course_id')
        ->where('student_course.created_at', '>=', $sixMonthsAgo)
        ->orderBy('student_course.created_at')
        ->pluck('student_course.created_at')
        ->groupBy(fn ($date) => Carbon::parse($date)->format('M'))
        ->map(fn ($rows, $month) => ['month' => $month, 'student_count' => $rows->count()])
        ->values()
        ->all();
}
```

- [ ] **Step 9: Run both drivers and confirm they pass**

Run: `php artisan test tests/Unit/Services/HomePageServiceTest.php`
Run: `DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test tests/Unit/Services/HomePageServiceTest.php`
Expected: PASS on both

- [ ] **Step 10: Checkpoint — full suite**

Run: `php artisan test`
Expected: no new failures. Report the result. **Do not commit.**

---

### Task 2: FileStorageService

Shared by all four upload paths. Built first because Library and Avatar both depend on it.

**Files:**
- Create: `app/Interfaces/FileStorageServiceInterface.php`
- Create: `app/Services/FileStorageService.php`
- Modify: `app/Providers/AppServiceProvider.php` (add binding)
- Test: `tests/Unit/Services/FileStorageServiceTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `store(UploadedFile $file, string $folder): string` returning a public URL; `delete(string $url): bool`

- [ ] **Step 1: Write the failing test**

```php
<?php
namespace Tests\Unit\Services;

use App\Services\FileStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FileStorageServiceTest extends TestCase
{
    public function test_store_puts_file_on_public_disk_and_returns_url(): void
    {
        Storage::fake('public');
        $service = new FileStorageService();

        $url = $service->store(UploadedFile::fake()->image('poster.jpg'), 'placement-tests');

        $this->assertStringContainsString('/storage/placement-tests/', $url);
        Storage::disk('public')->assertExists(
            str_replace('/storage/', '', parse_url($url, PHP_URL_PATH))
        );
    }

    public function test_delete_removes_a_previously_stored_file(): void
    {
        Storage::fake('public');
        $service = new FileStorageService();
        $url = $service->store(UploadedFile::fake()->create('notes.pdf', 10), 'library');

        $this->assertTrue($service->delete($url));
        Storage::disk('public')->assertMissing(
            str_replace('/storage/', '', parse_url($url, PHP_URL_PATH))
        );
    }
}
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php artisan test tests/Unit/Services/FileStorageServiceTest.php`
Expected: FAIL — `Class "App\Services\FileStorageService" not found`

- [ ] **Step 3: Write the interface**

```php
<?php
namespace App\Interfaces;

use Illuminate\Http\UploadedFile;

interface FileStorageServiceInterface
{
    public function store(UploadedFile $file, string $folder): string;

    public function delete(string $url): bool;
}
```

- [ ] **Step 4: Write the service**

```php
<?php
namespace App\Services;

use App\Interfaces\FileStorageServiceInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Override;

class FileStorageService implements FileStorageServiceInterface
{
    #[Override]
    public function store(UploadedFile $file, string $folder): string
    {
        $name = Str::uuid() . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs($folder, $name, 'public');

        return Storage::disk('public')->url($path);
    }

    #[Override]
    public function delete(string $url): bool
    {
        $path = ltrim(str_replace('/storage/', '', parse_url($url, PHP_URL_PATH) ?? ''), '/');

        if ($path === '' || ! Storage::disk('public')->exists($path)) {
            return false;
        }

        return Storage::disk('public')->delete($path);
    }
}
```

- [ ] **Step 5: Bind it in AppServiceProvider**

Add to `register()`:

```php
$this->app->bind(FileStorageServiceInterface::class, FileStorageService::class);
```

- [ ] **Step 6: Run the tests and confirm they pass**

Run: `php artisan test tests/Unit/Services/FileStorageServiceTest.php`
Expected: PASS (2 tests)

- [ ] **Step 7: Checkpoint**

Run `php artisan storage:link` once so uploaded files are reachable in local dev. Report and stop. **Do not commit.**

---

### Task 3: Enums, migrations, models

**Files:**
- Create: `app/Enums/PlacementTestStatus.php`
- Create: `app/Enums/LibraryFileType.php`
- Create: `database/migrations/2026_08_02_000001_add_institute_details_to_branches_table.php`
- Create: `database/migrations/2026_08_02_000002_create_placement_tests_table.php`
- Create: `database/migrations/2026_08_02_000003_create_library_files_table.php`
- Create: `app/Models/PlacementTest.php`
- Create: `app/Models/LibraryFile.php`
- Modify: `app/Models/Branch.php` (add the four new columns to `$fillable`)
- Test: `tests/Unit/Models/LibrarySchemaTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `PlacementTest` and `LibraryFile` models; `PlacementTestStatus::values()` → `['Active','Inactive']`; `LibraryFileType::values()` → `['PDF','Audio','Video']`; `branches.email|landline_number|address|description`

- [ ] **Step 1: Write the failing test**

```php
<?php
namespace Tests\Unit\Models;

use App\Enums\{LibraryFileType, PlacementTestStatus};
use App\Models\{Branch, Language, LibraryFile, PlacementTest};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LibrarySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_placement_test_belongs_to_a_language(): void
    {
        $language = Language::create(['name' => 'English']);
        $test = PlacementTest::create([
            'test_name' => 'English Test', 'language_id' => $language->id,
            'question_count' => 20, 'duration_minutes' => 30,
            'status' => PlacementTestStatus::ACTIVE->value,
            'test_file' => 'http://localhost/storage/placement-tests/a.pdf',
        ]);

        $this->assertSame('English', $test->language->name);
        $this->assertSame(PlacementTestStatus::ACTIVE, $test->status);
    }

    public function test_library_file_stores_size_and_type(): void
    {
        $language = Language::create(['name' => 'German']);
        $file = LibraryFile::create([
            'file_name' => 'Grammar.pdf', 'file_type' => LibraryFileType::PDF->value,
            'size_bytes' => 2097152, 'language_id' => $language->id,
            'path' => 'http://localhost/storage/library/g.pdf',
        ]);

        $this->assertSame(2097152, $file->size_bytes);
        $this->assertSame(LibraryFileType::PDF, $file->file_type);
    }

    public function test_branch_accepts_institute_details(): void
    {
        $branch = Branch::factory()->create([
            'email' => 'lingo@test.com', 'landline_number' => '12345678',
            'address' => 'Damascus', 'description' => 'Main branch',
        ]);

        $this->assertSame('lingo@test.com', $branch->fresh()->email);
    }
}
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php artisan test tests/Unit/Models/LibrarySchemaTest.php`
Expected: FAIL — `Class "App\Enums\PlacementTestStatus" not found`

- [ ] **Step 3: Write both enums**

```php
<?php
namespace App\Enums;

enum PlacementTestStatus: string
{
    case ACTIVE = 'Active';
    case INACTIVE = 'Inactive';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
```

```php
<?php
namespace App\Enums;

enum LibraryFileType: string
{
    case PDF = 'PDF';
    case AUDIO = 'Audio';
    case VIDEO = 'Video';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
```

- [ ] **Step 4: Write the three migrations**

```php
// 2026_08_02_000001_add_institute_details_to_branches_table.php — up()
Schema::table('branches', function (Blueprint $table) {
    $table->string('email')->nullable()->after('phone');
    $table->string('landline_number')->nullable()->after('email');
    $table->string('address')->nullable()->after('landline_number');
    $table->text('description')->nullable()->after('address');
});
// down()
Schema::table('branches', function (Blueprint $table) {
    $table->dropColumn(['email', 'landline_number', 'address', 'description']);
});
```

```php
// 2026_08_02_000002_create_placement_tests_table.php — up()
Schema::create('placement_tests', function (Blueprint $table) {
    $table->id();
    $table->string('test_name');
    $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
    $table->unsignedInteger('question_count');
    $table->unsignedInteger('duration_minutes');
    $table->enum('status', PlacementTestStatus::values())->default(PlacementTestStatus::ACTIVE->value);
    $table->string('test_file', 2048);
    $table->string('answer_file', 2048)->nullable();
    $table->string('media_file', 2048)->nullable();
    $table->timestamps();
    $table->softDeletes();
});
```

```php
// 2026_08_02_000003_create_library_files_table.php — up()
Schema::create('library_files', function (Blueprint $table) {
    $table->id();
    $table->string('file_name');
    $table->enum('file_type', LibraryFileType::values());
    $table->unsignedBigInteger('size_bytes');
    $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
    $table->string('path', 2048);
    $table->timestamps();
    $table->softDeletes();
});
```

Each migration `use`s its enum at the top, matching how `create_operating_hours_table` uses `DayOfWeek`.

- [ ] **Step 5: Write both models**

```php
<?php
namespace App\Models;

use App\Enums\PlacementTestStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PlacementTest extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'test_name', 'language_id', 'question_count',
        'duration_minutes', 'status', 'test_file', 'answer_file', 'media_file',
    ];

    protected $casts = ['status' => PlacementTestStatus::class];

    public function language()
    {
        return $this->belongsTo(Language::class);
    }
}
```

```php
<?php
namespace App\Models;

use App\Enums\LibraryFileType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LibraryFile extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['file_name', 'file_type', 'size_bytes', 'language_id', 'path'];

    protected $casts = ['file_type' => LibraryFileType::class, 'size_bytes' => 'integer'];

    public function language()
    {
        return $this->belongsTo(Language::class);
    }
}
```

Neither uses `BelongsToBranch` — the library is institute-wide.

- [ ] **Step 6: Add the new columns to `Branch::$fillable`**

```php
protected $fillable = [
    'name', 'area_id', 'phone', 'is_active',
    'email', 'landline_number', 'address', 'description',
];
```

- [ ] **Step 7: Create a BranchFactory (the test needs it)**

```php
<?php
namespace Database\Factories;

use App\Models\{Area, Branch};
use Illuminate\Database\Eloquent\Factories\Factory;

class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'name'    => fake()->company(),
            'area_id' => Area::factory(),
            'phone'   => fake()->phoneNumber(),
        ];
    }
}
```

Add `AreaFactory` and `GovernorateFactory` the same way — `Area` needs a `governorate_id`, and `Governorate.name` is unique so use `fake()->unique()->city()`.

- [ ] **Step 8: Run migrations and the test**

Run: `php artisan migrate`
Run: `php artisan test tests/Unit/Models/LibrarySchemaTest.php`
Expected: PASS (3 tests)

- [ ] **Step 9: Checkpoint**

Run: `php artisan test`. Report. **Do not commit.**

---

### Task 4: Seeders

**Files:**
- Create: `database/seeders/OperatingHourSeeder.php`
- Create: `database/seeders/PlacementTestSeeder.php`
- Create: `database/seeders/LibraryFileSeeder.php`
- Modify: `database/seeders/BranchSeeder.php`
- Modify: `database/seeders/UserSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`

**Interfaces:**
- Consumes: `PlacementTest`, `LibraryFile`, `branches` institute columns (Task 3)
- Produces: seeded data every later endpoint reads — 7 operating hours per branch, placement tests, library files, soft-deleted users

- [ ] **Step 1: Extend BranchSeeder with institute details**

Inside the existing loop, add to each `$B[]` entry:

```php
'phone'           => '+963 123 456 78' . $index,
'email'           => "branch{$index}@linguaphone.com",
'landline_number' => '1234 567' . $index,
'address'         => 'Damascus, Branch ' . ($index + 1),
'description'     => 'Linguaphone language institute, branch ' . ($index + 1) . '.',
```

- [ ] **Step 2: Extend UserSeeder with removed users**

```php
public function run(): void
{
    User::factory()->count(150)->create();

    // Soft-deleted users so getAllRemovedUsers returns real rows
    User::factory()->count(5)->create()->each(fn (User $user) => $user->delete());
}
```

- [ ] **Step 3: Write OperatingHourSeeder**

```php
<?php
namespace Database\Seeders;

use App\Enums\DayOfWeek;
use App\Models\{Branch, OperatingHour};
use Illuminate\Database\Seeder;

class OperatingHourSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Branch::all() as $branch) {
            foreach (DayOfWeek::cases() as $day) {
                $isClosed = $day === DayOfWeek::FRIDAY;

                OperatingHour::withoutGlobalScopes()->updateOrCreate(
                    ['branch_id' => $branch->id, 'day' => $day->value],
                    [
                        'open_hour'  => $isClosed ? null : '09:00:00',
                        'close_hour' => $isClosed ? null : '17:00:00',
                        'is_closed'  => $isClosed,
                    ]
                );
            }
        }
    }
}
```

`withoutGlobalScopes()` is required — `OperatingHour` uses `BelongsToBranch`, and seeders run with no authenticated user.

- [ ] **Step 4: Write PlacementTestSeeder and LibraryFileSeeder**

```php
<?php
namespace Database\Seeders;

use App\Enums\PlacementTestStatus;
use App\Models\{Language, PlacementTest};
use Illuminate\Database\Seeder;

class PlacementTestSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Language::all() as $language) {
            PlacementTest::create([
                'test_name'        => "{$language->name} Placement Test",
                'language_id'      => $language->id,
                'question_count'   => 20,
                'duration_minutes' => 30,
                'status'           => PlacementTestStatus::ACTIVE->value,
                'test_file'        => url("/storage/placement-tests/{$language->name}-test.pdf"),
                'answer_file'      => url("/storage/placement-tests/{$language->name}-answers.pdf"),
            ]);
        }
    }
}
```

```php
<?php
namespace Database\Seeders;

use App\Enums\LibraryFileType;
use App\Models\{Language, LibraryFile};
use Illuminate\Database\Seeder;

class LibraryFileSeeder extends Seeder
{
    public function run(): void
    {
        $samples = [
            ['Grammar.pdf',   LibraryFileType::PDF,   2097152],
            ['Listening.mp3', LibraryFileType::AUDIO, 5242880],
            ['Lesson1.mp4',   LibraryFileType::VIDEO, 20971520],
        ];

        foreach (Language::all() as $language) {
            foreach ($samples as [$name, $type, $size]) {
                LibraryFile::create([
                    'file_name'   => $name,
                    'file_type'   => $type->value,
                    'size_bytes'  => $size,
                    'language_id' => $language->id,
                    'path'        => url("/storage/library/{$language->id}-{$name}"),
                ]);
            }
        }
    }
}
```

Note in a comment that `library_files` is seed-only: the Admin collection has no upload endpoint for language files (that's Secretary FR 4.3–4.6).

- [ ] **Step 5: Register the three seeders**

In `DatabaseSeeder::run()`, after `LanguageSeeder::class` — both new tables have a `language_id` FK — and `OperatingHourSeeder` after `BranchSeeder`:

```php
BranchSeeder::class,
OperatingHourSeeder::class,
...
LanguageSeeder::class,
PlacementTestSeeder::class,
LibraryFileSeeder::class,
```

- [ ] **Step 6: Run and verify**

Run: `php artisan migrate:fresh --seed`
Expected: completes with no errors. Confirm counts are non-zero for `operating_hours`, `placement_tests`, `library_files`, and soft-deleted users (`SELECT COUNT(*) FROM users WHERE deleted_at IS NOT NULL` → 5).

- [ ] **Step 7: Checkpoint** — report and stop. **Do not commit.**

---

### Task 5: Library — getAllLanguagesFiles

The first full vertical slice. Later tasks copy this shape.

**Files:**
- Create: `app/Interfaces/AdminInterfaces/LibraryFileServiceInterface.php`
- Create: `app/Services/LibraryFileService.php`
- Create: `app/Decorators/LibraryFileService/CachedLibraryFileService.php`
- Create: `app/Decorators/LibraryFileService/LoggedLibraryFileService.php`
- Create: `app/Http/Resources/LibraryFileResource.php`
- Create: `app/Http/Controllers/Api/LibraryController.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/LibraryFileServiceTest.php`

**Interfaces:**
- Consumes: `LibraryFile` (Task 3)
- Produces: `LibraryFileServiceInterface::getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator`

- [ ] **Step 1: Write the failing test**

```php
<?php
namespace Tests\Unit\Services;

use App\Enums\LibraryFileType;
use App\Models\{Language, LibraryFile};
use App\Services\LibraryFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LibraryFileServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_paginated_files_with_language_loaded(): void
    {
        $language = Language::create(['name' => 'English']);
        LibraryFile::factory()->count(12)->create(['language_id' => $language->id]);

        $result = (new LibraryFileService())->getAllLanguagesFiles(10);

        $this->assertCount(10, $result->items());
        $this->assertSame(12, $result->total());
        $this->assertTrue($result->items()[0]->relationLoaded('language'));
    }
}
```

Add a `LibraryFileFactory` producing `file_name`, `file_type` (`fake()->randomElement(LibraryFileType::values())`), `size_bytes`, `path`.

- [ ] **Step 2: Run it and confirm it fails**

Run: `php artisan test tests/Unit/Services/LibraryFileServiceTest.php`
Expected: FAIL — service class not found

- [ ] **Step 3: Write the interface and service**

```php
<?php
namespace App\Interfaces\AdminInterfaces;

use Illuminate\Pagination\LengthAwarePaginator;

interface LibraryFileServiceInterface
{
    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator;
}
```

```php
<?php
namespace App\Services;

use App\Interfaces\AdminInterfaces\LibraryFileServiceInterface;
use App\Models\LibraryFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

class LibraryFileService implements LibraryFileServiceInterface
{
    #[Override]
    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator
    {
        // Eager load the language to avoid N+1 when the Resource reads $file->language->name
        return LibraryFile::with('language')->latest()->paginate($perPage);
    }
}
```

- [ ] **Step 4: Write both decorators**

```php
<?php
namespace App\Decorators\LibraryFileService;

use App\Interfaces\AdminInterfaces\LibraryFileServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedLibraryFileService implements LibraryFileServiceInterface
{
    public function __construct(private LibraryFileServiceInterface $innerService) {}

    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator
    {
        // No write methods on this service, so a plain per-page key needs no invalidation
        $page = request()->integer('page', 1);

        return Cache::remember("library_files_page_{$page}_{$perPage}", 3600,
            fn () => $this->innerService->getAllLanguagesFiles($perPage));
    }
}
```

```php
<?php
namespace App\Decorators\LibraryFileService;

use App\Interfaces\AdminInterfaces\LibraryFileServiceInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedLibraryFileService implements LibraryFileServiceInterface
{
    public function __construct(private LibraryFileServiceInterface $innerService) {}

    public function getAllLanguagesFiles(int $perPage = 10): LengthAwarePaginator
    {
        $start = microtime(true);
        Log::info('[LibraryFileService] Fetching language files');

        try {
            $result = $this->innerService->getAllLanguagesFiles($perPage);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[LibraryFileService] Fetched language files in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error('[LibraryFileService] FAILED: ' . $e->getMessage());
            throw $e;
        }
    }
}
```

- [ ] **Step 5: Write the Resource**

Matches GET-ALL-LANGUAGES-FILES exactly — `fileCode` is the PK, `uploadDate` is ISO-8601 UTC, `downloadUrl` is the stored public URL (no route behind it, per the spec).

```php
<?php
namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LibraryFileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'fileCode'    => $this->id,
            'fileName'    => $this->file_name,
            'fileType'    => $this->file_type->value,
            'sizeBytes'   => $this->size_bytes,
            'uploadDate'  => $this->created_at?->toIso8601ZuluString(),
            'language'    => $this->language->name ?? null,
            'downloadUrl' => $this->path,
        ];
    }
}
```

- [ ] **Step 6: Write the controller**

`pagination` is a **root-level sibling** of `data` for this endpoint only.

```php
<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LibraryFileResource;
use App\Interfaces\AdminInterfaces\LibraryFileServiceInterface;
use Illuminate\Http\JsonResponse;

class LibraryController extends Controller
{
    public function __construct(
        private readonly LibraryFileServiceInterface $libraryFileService,
    ) {}

    public function getAllLanguagesFiles(): JsonResponse
    {
        $files = $this->libraryFileService->getAllLanguagesFiles(10);

        return response()->json([
            'status'     => true,
            'message'    => 'Files has beed retreived successfully.',
            'data'       => LibraryFileResource::collection($files->items()),
            'pagination' => [
                'totalItems'  => $files->total(),
                'pageSize'    => $files->perPage(),
                'currentPage' => $files->currentPage(),
                'totalPages'  => $files->lastPage(),
                'nextPageUrl' => $files->nextPageUrl(),
            ],
        ], 200);
    }
}
```

The message string reproduces the contract's own wording, typos included.

- [ ] **Step 7: Bind and route**

`AppServiceProvider::register()`:

```php
$this->app->bind(LibraryFileServiceInterface::class, function ($app) {
    return new LoggedLibraryFileService(
        new CachedLibraryFileService($app->make(LibraryFileService::class))
    );
});
```

`routes/api.php`, inside the `auth:sanctum` group:

```php
Route::get('/getAllLanguagesFiles', [LibraryController::class, 'getAllLanguagesFiles']);
```

- [ ] **Step 8: Run tests and verify the endpoint**

Run: `php artisan test tests/Unit/Services/LibraryFileServiceTest.php`
Expected: PASS

Verify manually against the contract shape (`status`, `message`, `data[]`, root-level `pagination`) with a valid Sanctum token.

- [ ] **Step 9: Checkpoint** — `php artisan test`, report, stop. **Do not commit.**

---

### Task 6: Library — getAllPlacementTestFiles

**Files:**
- Create: `app/Interfaces/AdminInterfaces/PlacementTestServiceInterface.php`
- Create: `app/Services/PlacementTestService.php`
- Create: `app/Decorators/PlacementTestService/CachedPlacementTestService.php`
- Create: `app/Decorators/PlacementTestService/LoggedPlacementTestService.php`
- Create: `app/Http/Resources/PlacementTestResource.php`
- Modify: `app/Http/Controllers/Api/LibraryController.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/PlacementTestServiceTest.php`

**Interfaces:**
- Consumes: `PlacementTest` (Task 3)
- Produces: `PlacementTestServiceInterface` with all four methods declared now — `getAllPaginated(int $perPage = 10): LengthAwarePaginator`, `create(array $data, array $files): PlacementTest`, `update(int $id, array $data, array $files): PlacementTest`, `delete(int $id): bool`. Tasks 7–9 fill in the last three.

- [ ] **Step 1: Write the failing test**

Create the test class with the `service()` helper that Tasks 7, 8 and 9 all reuse:

```php
<?php
namespace Tests\Unit\Services;

use App\Enums\PlacementTestStatus;
use App\Interfaces\FileStorageServiceInterface;
use App\Models\{Language, PlacementTest};
use App\Services\PlacementTestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PlacementTestServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PlacementTestService
    {
        return new PlacementTestService(app(FileStorageServiceInterface::class));
    }

    public function test_returns_paginated_tests_with_language_loaded(): void
    {
        $language = Language::create(['name' => 'English']);
        PlacementTest::factory()->count(11)->create(['language_id' => $language->id]);

        $result = $this->service()->getAllPaginated(10);

        $this->assertCount(10, $result->items());
        $this->assertSame(11, $result->total());
    }
}
```

Add a `PlacementTestFactory` producing `test_name`, `question_count`, `duration_minutes`,
`status => PlacementTestStatus::ACTIVE->value` and a `test_file` URL.

- [ ] **Step 2: Run it and confirm it fails**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php`
Expected: FAIL — class not found

- [ ] **Step 3: Write the interface with all four signatures**

```php
<?php
namespace App\Interfaces\AdminInterfaces;

use App\Models\PlacementTest;
use Illuminate\Pagination\LengthAwarePaginator;

interface PlacementTestServiceInterface
{
    public function getAllPaginated(int $perPage = 10): LengthAwarePaginator;

    /** @param array<string, \Illuminate\Http\UploadedFile|null> $files */
    public function create(array $data, array $files): PlacementTest;

    /** @param array<string, \Illuminate\Http\UploadedFile|null> $files */
    public function update(int $id, array $data, array $files): PlacementTest;

    public function delete(int $id): bool;
}
```

- [ ] **Step 4: Write the service with `getAllPaginated` implemented**

The other three methods are added in Tasks 7–9; declare them now throwing `\LogicException('Not implemented yet')` so the class satisfies the interface and the suite stays green.

```php
public function __construct(private readonly FileStorageServiceInterface $fileStorage) {}

#[Override]
public function getAllPaginated(int $perPage = 10): LengthAwarePaginator
{
    return PlacementTest::with('language')->latest()->paginate($perPage);
}
```

- [ ] **Step 4b: Extend the LibraryController constructor**

Task 5 created it with one dependency. It now takes two:

```php
public function __construct(
    private readonly LibraryFileServiceInterface $libraryFileService,
    private readonly PlacementTestServiceInterface $placementTestService,
) {}
```

- [ ] **Step 5: Write the decorators using the version-key strategy**

```php
public function getAllPaginated(int $perPage = 10): LengthAwarePaginator
{
    $version = Cache::get('placement_tests_version', 1);
    $page    = request()->integer('page', 1);

    return Cache::remember("placement_tests_v{$version}_page_{$page}_{$perPage}", 3600,
        fn () => $this->innerService->getAllPaginated($perPage));
}

public function create(array $data, array $files): PlacementTest
{
    $result = $this->innerService->create($data, $files);
    Cache::increment('placement_tests_version');   // orphans every cached page at once
    return $result;
}
```

`update` and `delete` follow the identical pass-through-then-increment shape. `Cache::increment` on a missing key initialises it, so no seeding of the version key is required.

The Logged decorator mirrors `LoggedCourseService` for all four methods.

- [ ] **Step 6: Write the Resource**

```php
return [
    'testId'          => $this->id,
    'testName'        => $this->test_name,
    'language'        => $this->language->name ?? null,
    'questionCount'   => $this->question_count,
    'durationMinutes' => $this->duration_minutes,
    'status'          => $this->status->value,
    'actions'         => [
        'viewUrl'   => url("/api/editTestFile/{$this->id}"),
        'editUrl'   => url("/api/editTestFile/{$this->id}"),
        'deleteUrl' => url("/api/deleteTestFile/{$this->id}"),
    ],
];
```

`viewUrl` points at the edit path — no GET-single-test request is documented, so no route is created for it.

- [ ] **Step 7: Add the controller method — `pagination` nests inside `data` here**

```php
public function getAllPlacementTestFiles(): JsonResponse
{
    $tests = $this->placementTestService->getAllPaginated(10);

    return response()->json([
        'status'  => true,
        'message' => 'Placement tests retrieved successfully.',
        'data'    => [
            'items'      => PlacementTestResource::collection($tests->items()),
            'pagination' => [
                'totalItems'  => $tests->total(),
                'pageSize'    => $tests->perPage(),
                'currentPage' => $tests->currentPage(),
                'totalPages'  => $tests->lastPage(),
                'nextPageUrl' => $tests->nextPageUrl(),
            ],
        ],
    ], 200);
}
```

- [ ] **Step 8: Bind, route, run**

Binding mirrors Task 5. Route: `Route::get('/getAllPlacementTestFiles', [LibraryController::class, 'getAllPlacementTestFiles']);`

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php`
Expected: PASS

- [ ] **Step 9: Checkpoint** — report, stop. **Do not commit.**

---

### Task 7: Library — addTestFile

**Files:**
- Create: `app/Http/Requests/AddTestFileRequest.php`
- Modify: `app/Services/PlacementTestService.php` (implement `create`)
- Modify: `app/Http/Controllers/Api/LibraryController.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/PlacementTestServiceTest.php`

**Interfaces:**
- Consumes: `FileStorageServiceInterface::store()` (Task 2), `PlacementTestServiceInterface::create()` (Task 6)
- Produces: a persisted `PlacementTest` with up to three stored file URLs

- [ ] **Step 1: Write two failing tests — the happy path and the rollback**

```php
public function test_create_stores_files_and_persists_the_row(): void
{
    Storage::fake('public');
    $language = Language::create(['name' => 'English']);

    $test = $this->service()->create(
        ['testName' => 'English Placement Level 1', 'language' => 'English',
         'questionCount' => 50, 'durationMinutes' => 45],
        ['testFile'   => UploadedFile::fake()->create('test.pdf', 100),
         'answerFile' => UploadedFile::fake()->create('answers.pdf', 50),
         'mediaFile'  => null]
    );

    $this->assertDatabaseHas('placement_tests', [
        'test_name' => 'English Placement Level 1',
        'language_id' => $language->id,
        'status' => PlacementTestStatus::ACTIVE->value,
    ]);
    $this->assertNotNull($test->test_file);
    $this->assertNull($test->media_file);
    Storage::disk('public')->assertExists('placement-tests/' . basename($test->test_file));
}

public function test_create_deletes_uploaded_files_when_the_insert_fails(): void
{
    Storage::fake('public');
    Language::create(['name' => 'English']);

    // question_count is unsignedInteger and NOT NULL — omitting it forces the insert to throw
    try {
        $this->service()->create(
            ['testName' => 'Broken', 'language' => 'English', 'durationMinutes' => 45],
            ['testFile' => UploadedFile::fake()->create('test.pdf', 10),
             'answerFile' => null, 'mediaFile' => null]
        );
        $this->fail('Expected the insert to throw.');
    } catch (\Throwable) {
        // no orphan may survive a failed create
        $this->assertEmpty(Storage::disk('public')->files('placement-tests'));
    }
}
```

- [ ] **Step 2: Run and confirm both fail**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php`
Expected: FAIL — `LogicException: Not implemented yet`

- [ ] **Step 3: Implement `create` with compensating deletes**

```php
#[Override]
public function create(array $data, array $files): PlacementTest
{
    $stored = [];

    try {
        return DB::transaction(function () use ($data, $files, &$stored) {
            $languageId = Language::where('name', $data['language'])->value('id');

            foreach (['testFile' => 'test_file', 'answerFile' => 'answer_file', 'mediaFile' => 'media_file'] as $input => $column) {
                if (! empty($files[$input])) {
                    $stored[$column] = $this->fileStorage->store($files[$input], 'placement-tests');
                }
            }

            return PlacementTest::create([
                'test_name'        => $data['testName'],
                'language_id'      => $languageId,
                'question_count'   => $data['questionCount'] ?? null,
                'duration_minutes' => $data['durationMinutes'],
                'status'           => PlacementTestStatus::ACTIVE->value,
                ...$stored,
            ]);
        });
    } catch (\Throwable $e) {
        // The filesystem is not transactional — undo every file already written
        foreach ($stored as $url) {
            $this->fileStorage->delete($url);
        }
        throw $e;
    }
}
```

- [ ] **Step 4: Write the FormRequest**

`status` is deliberately absent — the contract never sends it.

```php
public function rules(): array
{
    return [
        'testName'        => 'required|string|max:255',
        'language'        => 'required|string|exists:languages,name',
        'questionCount'   => 'required|integer|min:1',
        'durationMinutes' => 'required|integer|min:1',
        'testFile'        => 'required|file|mimes:pdf,doc,docx|max:10240',
        'answerFile'      => 'nullable|file|mimes:pdf,doc,docx|max:10240',
        'mediaFile'       => 'nullable|file|mimes:jpg,jpeg,png,mp3,mp4|max:51200',
    ];
}
```

- [ ] **Step 5: Add the controller method — returns 201**

```php
public function addTestFile(AddTestFileRequest $request): JsonResponse
{
    $test = $this->placementTestService->create(
        $request->validated(),
        ['testFile'   => $request->file('testFile'),
         'answerFile' => $request->file('answerFile'),
         'mediaFile'  => $request->file('mediaFile')]
    );

    return response()->json([
        'status'  => true,
        'message' => 'Placement test created successfully.',
        'data'    => new PlacementTestResource($test->load('language')),
    ], 201);
}
```

Route: `Route::post('/addTestFile', [LibraryController::class, 'addTestFile']);`

- [ ] **Step 6: Run and confirm both tests pass**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php`
Expected: PASS

- [ ] **Step 7: Checkpoint** — report, stop. **Do not commit.**

---

### Task 8: Library — editTestFile

**Files:**
- Create: `app/Http/Requests/EditTestFileRequest.php`
- Modify: `app/Services/PlacementTestService.php` (implement `update`)
- Modify: `app/Http/Controllers/Api/LibraryController.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/PlacementTestServiceTest.php`

**Interfaces:**
- Consumes: `PlacementTestServiceInterface::update()`, `FileStorageServiceInterface::store()` and `::delete()`
- Produces: an updated `PlacementTest`

- [ ] **Step 1: Write the failing test — replacement deletes the old file, omission preserves it**

```php
public function test_update_replaces_only_the_files_that_were_sent(): void
{
    Storage::fake('public');
    $language = Language::create(['name' => 'English']);
    $test = PlacementTest::factory()->create([
        'language_id' => $language->id,
        'test_file'   => url('/storage/placement-tests/old-test.pdf'),
        'answer_file' => url('/storage/placement-tests/old-answers.pdf'),
    ]);
    Storage::disk('public')->put('placement-tests/old-test.pdf', 'x');
    Storage::disk('public')->put('placement-tests/old-answers.pdf', 'x');

    $updated = $this->service()->update($test->id,
        ['testName' => 'Renamed', 'language' => 'English',
         'questionCount' => 60, 'durationMinutes' => 50],
        ['testFile' => UploadedFile::fake()->create('new-test.pdf', 20),
         'answerFile' => null, 'mediaFile' => null]
    );

    $this->assertSame('Renamed', $updated->test_name);
    Storage::disk('public')->assertMissing('placement-tests/old-test.pdf');   // replaced
    Storage::disk('public')->assertExists('placement-tests/old-answers.pdf'); // untouched
}
```

- [ ] **Step 2: Run and confirm it fails**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php --filter=test_update_replaces`
Expected: FAIL — `LogicException: Not implemented yet`

- [ ] **Step 3: Implement `update`**

```php
#[Override]
public function update(int $id, array $data, array $files): PlacementTest
{
    $test   = PlacementTest::findOrFail($id);
    $stored = [];
    $replaced = [];

    try {
        return DB::transaction(function () use ($test, $data, $files, &$stored, &$replaced) {
            foreach (['testFile' => 'test_file', 'answerFile' => 'answer_file', 'mediaFile' => 'media_file'] as $input => $column) {
                if (! empty($files[$input])) {
                    $stored[$column] = $this->fileStorage->store($files[$input], 'placement-tests');
                    if ($test->{$column}) {
                        $replaced[] = $test->{$column};
                    }
                }
            }

            $test->update([
                'test_name'        => $data['testName'],
                'language_id'      => Language::where('name', $data['language'])->value('id'),
                'question_count'   => $data['questionCount'],
                'duration_minutes' => $data['durationMinutes'],
                ...$stored,
            ]);

            // Only once the row is safely updated do we drop the superseded files
            foreach ($replaced as $oldUrl) {
                $this->fileStorage->delete($oldUrl);
            }

            return $test->fresh();
        });
    } catch (\Throwable $e) {
        foreach ($stored as $url) {
            $this->fileStorage->delete($url);
        }
        throw $e;
    }
}
```

Old files are deleted *after* the update succeeds; new files are deleted if it doesn't. Neither path leaves an orphan or destroys a file still referenced by a row.

- [ ] **Step 4: Write EditTestFileRequest**

Identical to `AddTestFileRequest` except `testFile` becomes `nullable` — all three files are optional on edit.

- [ ] **Step 5: Add the controller method — returns 201 per the contract**

```php
public function editTestFile(EditTestFileRequest $request, int $id): JsonResponse
{
    try {
        $test = $this->placementTestService->update($id, $request->validated(), [
            'testFile'   => $request->file('testFile'),
            'answerFile' => $request->file('answerFile'),
            'mediaFile'  => $request->file('mediaFile'),
        ]);
    } catch (ModelNotFoundException) {
        return response()->json(['status' => false, 'message' => 'Placement test not found.'], 404);
    }

    return response()->json([
        'status'  => true,
        'message' => 'Placement test has been edited successfully.',
        'data'    => new PlacementTestResource($test->load('language')),
    ], 201);
}
```

Route: `Route::put('/editTestFile/{id}', [LibraryController::class, 'editTestFile']);`

- [ ] **Step 6: Run and confirm it passes**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php`
Expected: PASS

- [ ] **Step 7: Checkpoint** — report, stop. **Do not commit.**

---

### Task 9: Library — deleteTestFile

**Files:**
- Modify: `app/Services/PlacementTestService.php` (implement `delete`)
- Modify: `app/Models/PlacementTest.php` (add the `forceDeleted` event)
- Modify: `app/Http/Controllers/Api/LibraryController.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/Services/PlacementTestServiceTest.php`

**Interfaces:**
- Consumes: `PlacementTestServiceInterface::delete()`
- Produces: soft-deleted rows whose files survive until a force-delete

- [ ] **Step 1: Write the failing test**

```php
public function test_delete_soft_deletes_and_keeps_the_files(): void
{
    Storage::fake('public');
    $language = Language::create(['name' => 'English']);
    $test = PlacementTest::factory()->create([
        'language_id' => $language->id,
        'test_file'   => url('/storage/placement-tests/keep.pdf'),
    ]);
    Storage::disk('public')->put('placement-tests/keep.pdf', 'x');

    $this->assertTrue($this->service()->delete($test->id));

    $this->assertSoftDeleted('placement_tests', ['id' => $test->id]);
    Storage::disk('public')->assertExists('placement-tests/keep.pdf');
}

public function test_force_delete_removes_the_files(): void
{
    Storage::fake('public');
    $language = Language::create(['name' => 'English']);
    $test = PlacementTest::factory()->create([
        'language_id' => $language->id,
        'test_file'   => url('/storage/placement-tests/gone.pdf'),
    ]);
    Storage::disk('public')->put('placement-tests/gone.pdf', 'x');

    $test->forceDelete();

    Storage::disk('public')->assertMissing('placement-tests/gone.pdf');
}
```

- [ ] **Step 2: Run and confirm both fail**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php`
Expected: FAIL

- [ ] **Step 3: Implement `delete`**

```php
#[Override]
public function delete(int $id): bool
{
    // Soft delete only — files stay on disk so a restore isn't left pointing at nothing
    return (bool) PlacementTest::findOrFail($id)->delete();
}
```

- [ ] **Step 4: Add the `forceDeleted` hook to the model**

```php
protected static function booted(): void
{
    static::forceDeleted(function (PlacementTest $test) {
        $storage = app(FileStorageServiceInterface::class);

        foreach ([$test->test_file, $test->answer_file, $test->media_file] as $url) {
            if ($url) {
                $storage->delete($url);
            }
        }
    });
}
```

- [ ] **Step 5: Add the controller method**

```php
public function deleteTestFile(int $id): JsonResponse
{
    try {
        $this->placementTestService->delete($id);
    } catch (ModelNotFoundException) {
        return response()->json(['status' => false, 'message' => 'Placement test not found.'], 404);
    }

    return response()->json([
        'status'  => true,
        'message' => 'Placement test has been deleted successfully.',
    ], 200);
}
```

Route: `Route::delete('/deleteTestFile/{id}', [LibraryController::class, 'deleteTestFile']);`

- [ ] **Step 6: Run the whole Library suite**

Run: `php artisan test tests/Unit/Services/PlacementTestServiceTest.php tests/Unit/Services/LibraryFileServiceTest.php`
Expected: PASS — all 5 Library endpoints are now complete

- [ ] **Step 7: Checkpoint** — report, stop. **Do not commit.**

---

### Task 10: Settings — Personal Information (3 endpoints)

**Files:**
- Create: `app/Interfaces/AdminInterfaces/ProfileServiceInterface.php`
- Create: `app/Services/ProfileService.php`
- Create: `app/Decorators/ProfileService/CachedProfileService.php`
- Create: `app/Decorators/ProfileService/LoggedProfileService.php`
- Create: `app/Http/Requests/UpdatePersonalInformationRequest.php`
- Create: `app/Http/Requests/UpdateAvatarRequest.php`
- Create: `app/Http/Resources/PersonalInformationResource.php`
- Create: `app/Http/Controllers/Api/ProfileController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/ProfileServiceTest.php`

**Interfaces:**
- Consumes: `FileStorageServiceInterface` (Task 2), the fixed `User::$fillable` (Task 1)
- Produces: `getPersonalInformation(int $userId): User`, `updatePersonalInformation(int $userId, array $data): User`, `updateAvatar(int $userId, UploadedFile $avatar): User`

- [ ] **Step 1: Write the failing tests**

```php
public function test_update_personal_information_persists_the_changes(): void
{
    $user = User::factory()->create(['first_name' => 'Old']);

    $updated = $this->service()->updatePersonalInformation($user->id, [
        'firstName' => 'Luanda', 'lastName' => 'Luanda',
        'email' => 'luanda@lingo.test', 'phoneNumber' => '+963 123 456 789',
    ]);

    $this->assertSame('Luanda', $updated->first_name);
    $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'luanda@lingo.test']);
}

public function test_update_avatar_stores_the_file_and_replaces_the_old_one(): void
{
    Storage::fake('public');
    $user = User::factory()->create(['profile_image' => url('/storage/avatars/old.jpg')]);
    Storage::disk('public')->put('avatars/old.jpg', 'x');

    $updated = $this->service()->updateAvatar($user->id, UploadedFile::fake()->image('new.jpg'));

    $this->assertNotSame(url('/storage/avatars/old.jpg'), $updated->profile_image);
    Storage::disk('public')->assertMissing('avatars/old.jpg');
}
```

- [ ] **Step 2: Run and confirm they fail**

Run: `php artisan test tests/Unit/Services/ProfileServiceTest.php`
Expected: FAIL — class not found

- [ ] **Step 3: Write the interface and service**

```php
#[Override]
public function getPersonalInformation(int $userId): User
{
    return User::findOrFail($userId);
}

#[Override]
public function updatePersonalInformation(int $userId, array $data): User
{
    $user = User::findOrFail($userId);

    $user->update([
        'first_name'   => $data['firstName'],
        'last_name'    => $data['lastName'],
        'email'        => $data['email'],
        'phone_number' => $data['phoneNumber'],
    ]);

    return $user->fresh();
}

#[Override]
public function updateAvatar(int $userId, UploadedFile $avatar): User
{
    $user = User::findOrFail($userId);
    $old  = $user->profile_image;

    $user->update(['profile_image' => $this->fileStorage->store($avatar, 'avatars')]);

    if ($old) {
        $this->fileStorage->delete($old);
    }

    return $user->fresh();
}
```

- [ ] **Step 4: Write the decorators**

Cached: key `profile_{userId}`, `Cache::remember` on read, `Cache::forget("profile_{$userId}")` after both writes. Logged: mirrors `LoggedCourseService` across all three methods.

- [ ] **Step 5: Write the FormRequests**

```php
// UpdatePersonalInformationRequest
return [
    'firstName'   => 'required|string|max:255',
    'lastName'    => 'required|string|max:255',
    'email'       => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->user()->id)],
    'phoneNumber' => 'required|string|max:30',
];

// UpdateAvatarRequest
return ['avatar' => 'required|image|mimes:jpg,jpeg,png|max:5120'];
```

The `ignore()` matters — without it, saving your own unchanged email fails validation.

- [ ] **Step 6: Write the Resource and controller**

```php
// PersonalInformationResource
return [
    'firstName'   => $this->first_name,
    'lastName'    => $this->last_name,
    'email'       => $this->email,
    'phoneNumber' => $this->phone_number,
    'avatarUrl'   => $this->profile_image,
    'actions'     => [
        'updateProfileUrl'  => url('/api/updatePersonalInformation'),
        'updateAvatarUrl'   => url('/api/updateAvatar'),
        // No change-password route exists — the OTP flow is out of scope, but the
        // contract lists this key, so the URL string is emitted as documented.
        'changePasswordUrl' => url('/api/changePassword'),
    ],
];
```

Controller: three methods, all using `$request->user()->id`. `updateAvatar` returns only `{avatarUrl}` in `data`, per its contract.

Routes:

```php
Route::get('/getPersonalInformation',    [ProfileController::class, 'getPersonalInformation']);
Route::post('/updatePersonalInformation',[ProfileController::class, 'updatePersonalInformation']);
Route::post('/updateAvatar',             [ProfileController::class, 'updateAvatar']);
```

- [ ] **Step 7: Bind, run, verify**

Run: `php artisan test tests/Unit/Services/ProfileServiceTest.php`
Expected: PASS

- [ ] **Step 8: Checkpoint** — report, stop. **Do not commit.**

---

### Task 11: Settings — Institute Information (2 endpoints)

**Files:**
- Create: `app/Interfaces/AdminInterfaces/InstituteServiceInterface.php`
- Create: `app/Services/InstituteService.php`
- Create: `app/Decorators/InstituteService/CachedInstituteService.php`
- Create: `app/Decorators/InstituteService/LoggedInstituteService.php`
- Create: `app/Http/Requests/UpdateInstituteInformationRequest.php`
- Create: `app/Http/Resources/InstituteInformationResource.php`
- Create: `app/Http/Controllers/Api/InstituteController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/InstituteServiceTest.php`

**Interfaces:**
- Consumes: the `branches` institute columns (Task 3)
- Produces: `getInstituteInformation(int $branchId): Branch`, `updateInstituteInformation(int $branchId, array $data): Branch`

- [ ] **Step 1: Write the failing test**

```php
public function test_update_institute_information_persists_all_six_fields(): void
{
    $branch = Branch::factory()->create();

    $updated = (new InstituteService())->updateInstituteInformation($branch->id, [
        'instituteName'  => 'Linguaphone',
        'address'        => 'Damascus',
        'email'          => 'Linguaphone@gmail.com',
        'mobileNumber'   => '+963123456789',
        'landlineNumber' => '12345678',
        'description'    => 'Updated description text goes here...',
    ]);

    $this->assertSame('Linguaphone', $updated->name);
    $this->assertSame('Damascus', $updated->address);
    $this->assertSame('+963123456789', $updated->phone);
    $this->assertSame('12345678', $updated->landline_number);
}
```

- [ ] **Step 2: Run and confirm it fails**

Run: `php artisan test tests/Unit/Services/InstituteServiceTest.php`
Expected: FAIL — class not found

- [ ] **Step 3: Write the interface and service**

```php
#[Override]
public function getInstituteInformation(int $branchId): Branch
{
    return Branch::findOrFail($branchId);
}

#[Override]
public function updateInstituteInformation(int $branchId, array $data): Branch
{
    $branch = Branch::findOrFail($branchId);

    // Contract field → column: instituteName→name, mobileNumber→phone
    $branch->update([
        'name'            => $data['instituteName'],
        'address'         => $data['address'],
        'email'           => $data['email'],
        'phone'           => $data['mobileNumber'],
        'landline_number' => $data['landlineNumber'],
        'description'     => $data['description'],
    ]);

    return $branch->fresh();
}
```

- [ ] **Step 4: Write the decorators**

Cached: `institute_info_{branchId}`, forget on update. Logged: as before.

- [ ] **Step 5: Write the FormRequest and Resource**

```php
// UpdateInstituteInformationRequest
return [
    'instituteName'  => 'required|string|max:255',
    'address'        => 'required|string|max:255',
    'email'          => 'required|email|max:255',
    'mobileNumber'   => 'required|string|max:30',
    'landlineNumber' => 'nullable|string|max:30',
    'description'    => 'nullable|string',
];

// InstituteInformationResource
return [
    'instituteName'  => $this->name,
    'address'        => $this->address,
    'email'          => $this->email,
    'mobileNumber'   => $this->phone,
    'landlineNumber' => $this->landline_number,
    'description'    => $this->description,
    'actions'        => ['updateInstituteUrl' => url('/api/updateInstituteInformation')],
];
```

- [ ] **Step 6: Write the controller with the no-branch guard**

Both methods resolve the branch from the authenticated admin; `employee` may be null.

```php
private function branchId(Request $request): ?int
{
    return $request->user()->employee?->branch_id;
}

public function getInstituteInformation(Request $request): JsonResponse
{
    if (! $branchId = $this->branchId($request)) {
        return response()->json([
            'status'  => false,
            'message' => 'Unauthorized. Your account is not linked to a branch.',
        ], 403);
    }

    return response()->json([
        'status'  => true,
        'message' => 'Institute information retrieved successfully.',
        'data'    => new InstituteInformationResource(
            $this->instituteService->getInstituteInformation($branchId)
        ),
    ], 200);
}
```

Routes:

```php
Route::get('/getInstituteInformation',   [InstituteController::class, 'getInstituteInformation']);
Route::put('/updateInstituteInformation',[InstituteController::class, 'updateInstituteInformation']);
```

- [ ] **Step 7: Bind, run**

Run: `php artisan test tests/Unit/Services/InstituteServiceTest.php`
Expected: PASS

- [ ] **Step 8: Checkpoint** — report, stop. **Do not commit.**

---

### Task 12: Settings — Working Hours (2 endpoints)

**Files:**
- ~~Modify: `app/Models/OperatingHour.php`~~ — **already fixed on 2026-08-02, no action needed**
- Create: `app/Interfaces/AdminInterfaces/WorkingHoursServiceInterface.php`
- Create: `app/Services/WorkingHoursService.php`
- Create: `app/Decorators/WorkingHoursService/CachedWorkingHoursService.php`
- Create: `app/Decorators/WorkingHoursService/LoggedWorkingHoursService.php`
- Create: `app/Http/Requests/EditWorkingHoursRequest.php`
- Create: `app/Http/Resources/WorkingHourResource.php`
- Modify: `app/Http/Controllers/Api/InstituteController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/WorkingHoursServiceTest.php`

**Interfaces:**
- Consumes: `OperatingHour`, `App\Enums\DayOfWeek`
- Produces: `getWorkingHours(int $branchId): Collection`, `editWorkingHours(int $branchId, array $workingHours): Collection`

**Prerequisite, already done.** `OperatingHour::$fillable` used to be
`['day','open_hour','close_hour','isClosed']` — `isClosed` is not a column (`is_closed` is), and
`branch_id` was missing, so both would have been silently dropped on every mass-assign. The user
approved the fix on 2026-08-02 and it is applied:

```php
protected $fillable = ['branch_id', 'day', 'open_hour', 'close_hour', 'is_closed'];
```

Verify it's still in place before starting; the `updateOrCreate` in Step 4 depends on it.

- [ ] **Step 1: Write the failing test**

```php
public function test_edit_working_hours_upserts_each_day(): void
{
    $branch = Branch::factory()->create();

    $result = (new WorkingHoursService())->editWorkingHours($branch->id, [
        ['dayOfWeek' => 0, 'openTime' => '09:00:00', 'closeTime' => '17:00:00', 'isClosed' => false],
        ['dayOfWeek' => 5, 'openTime' => null,       'closeTime' => null,       'isClosed' => true],
    ]);

    $this->assertCount(2, $result);
    $this->assertDatabaseHas('operating_hours', [
        'branch_id' => $branch->id, 'day' => 'Sunday', 'is_closed' => false,
    ]);
    $this->assertDatabaseHas('operating_hours', [
        'branch_id' => $branch->id, 'day' => 'Friday', 'is_closed' => true,
    ]);
}
```

`dayOfWeek: 0` is Sunday and `5` is Friday, per the contract's numbering.

- [ ] **Step 2: Run and confirm it fails**

Run: `php artisan test tests/Unit/Services/WorkingHoursServiceTest.php`
Expected: FAIL — class not found

- [ ] **Step 3: Write the day-index map**

The contract numbers days `0 = Sunday … 6 = Saturday`, while `App\Enums\DayOfWeek` is string-backed starting at Monday. `DayOfWeek` is **not** modified; the map lives in the service and the Resource:

```php
public const DAY_INDEX = [
    0 => DayOfWeek::SUNDAY,    1 => DayOfWeek::MONDAY,
    2 => DayOfWeek::TUESDAY,   3 => DayOfWeek::WEDNESDAY,
    4 => DayOfWeek::THURSDAY,  5 => DayOfWeek::FRIDAY,
    6 => DayOfWeek::SATURDAY,
];
```

- [ ] **Step 4: Write the service**

```php
#[Override]
public function getWorkingHours(int $branchId): Collection
{
    return OperatingHour::withoutGlobalScopes()
        ->where('branch_id', $branchId)
        ->get();
}

#[Override]
public function editWorkingHours(int $branchId, array $workingHours): Collection
{
    DB::transaction(function () use ($branchId, $workingHours) {
        foreach ($workingHours as $row) {
            OperatingHour::withoutGlobalScopes()->updateOrCreate(
                ['branch_id' => $branchId, 'day' => self::DAY_INDEX[$row['dayOfWeek']]->value],
                [
                    'open_hour'  => $row['isClosed'] ? null : $row['openTime'],
                    'close_hour' => $row['isClosed'] ? null : $row['closeTime'],
                    'is_closed'  => $row['isClosed'],
                ]
            );
        }
    });

    return $this->getWorkingHours($branchId);
}
```

`withoutGlobalScopes()` because `BelongsToBranch` would otherwise re-filter by the *authenticated* user's branch, which conflicts with an explicit `$branchId` argument and breaks entirely when no user is logged in (seeders, tests).

- [ ] **Step 5: Write the FormRequest**

```php
return [
    'workingHours'              => 'required|array|min:1|max:7',
    'workingHours.*.dayOfWeek'  => 'required|integer|between:0,6',
    'workingHours.*.isClosed'   => 'required|boolean',
    'workingHours.*.openTime'   => 'nullable|required_if:workingHours.*.isClosed,false|date_format:H:i:s',
    'workingHours.*.closeTime'  => 'nullable|required_if:workingHours.*.isClosed,false|date_format:H:i:s|after:workingHours.*.openTime',
];
```

- [ ] **Step 6: Write the Resource**

```php
private const DAY_NUMBER = [
    'Sunday' => 0, 'Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3,
    'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6,
];

public function toArray(Request $request): array
{
    $dayName = $this->day instanceof DayOfWeek ? $this->day->value : $this->day;

    return [
        'dayOfWeek' => self::DAY_NUMBER[$dayName],
        'dayName'   => $dayName,
        'openTime'  => $this->open_hour,
        'closeTime' => $this->close_hour,
        'isClosed'  => (bool) $this->is_closed,
    ];
}
```

- [ ] **Step 7: Add the two controller methods**

Both wrap the collection as `data.workingHours` with the `actions.updateWorkingHoursUrl` key, sorted by `dayOfWeek` so the array always runs Sunday → Saturday like the contract. Reuse the `branchId()` guard from Task 11.

Routes:

```php
Route::get('/getInstituteWorkingHours',  [InstituteController::class, 'getInstituteWorkingHours']);
Route::put('/editInstituteWorkingHours', [InstituteController::class, 'editInstituteWorkingHours']);
```

- [ ] **Step 8: Bind, run**

Run: `php artisan test tests/Unit/Services/WorkingHoursServiceTest.php`
Expected: PASS

- [ ] **Step 9: Checkpoint** — report, stop. **Do not commit.**

---

### Task 13: Settings — Removed Users (2 endpoints)

**Files:**
- Create: `app/Interfaces/AdminInterfaces/RemovedUserServiceInterface.php`
- Create: `app/Services/RemovedUserService.php`
- Create: `app/Decorators/RemovedUserService/CachedRemovedUserService.php`
- Create: `app/Decorators/RemovedUserService/LoggedRemovedUserService.php`
- Create: `app/Http/Resources/RemovedUserResource.php`
- Create: `app/Http/Controllers/Api/RemovedUserController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/RemovedUserServiceTest.php`

**Interfaces:**
- Consumes: `User` soft deletes
- Produces: `getAllRemovedUsersPaginated(int $perPage = 10): LengthAwarePaginator`, `activate(int $userId): User`

- [ ] **Step 1: Write the failing tests**

```php
public function test_only_soft_deleted_users_are_returned(): void
{
    User::factory()->count(3)->create();
    User::factory()->count(2)->create()->each(fn ($u) => $u->delete());

    $result = (new RemovedUserService())->getAllRemovedUsersPaginated(10);

    $this->assertSame(2, $result->total());
}

public function test_activate_restores_the_user_and_marks_them_active(): void
{
    $user = User::factory()->create(['is_active' => false]);
    $user->delete();

    $restored = (new RemovedUserService())->activate($user->id);

    $this->assertNull($restored->deleted_at);
    $this->assertTrue((bool) $restored->is_active);
}
```

- [ ] **Step 2: Run and confirm they fail**

Run: `php artisan test tests/Unit/Services/RemovedUserServiceTest.php`
Expected: FAIL — class not found

- [ ] **Step 3: Write the interface and service**

```php
#[Override]
public function getAllRemovedUsersPaginated(int $perPage = 10): LengthAwarePaginator
{
    // users has no branch_id (only employees does), so this is institute-wide by necessity
    return User::onlyTrashed()->with('roles')->latest('deleted_at')->paginate($perPage);
}

#[Override]
public function activate(int $userId): User
{
    $user = User::onlyTrashed()->findOrFail($userId);

    $user->restore();
    $user->update(['is_active' => true]);

    return $user->fresh();
}
```

- [ ] **Step 4: Write the decorators**

Version-key strategy, same as Task 6: read from `removed_users_v{n}_page_{n}`, `Cache::increment('removed_users_version')` after `activate`.

- [ ] **Step 5: Write the Resource**

```php
return [
    'userId'  => $this->id,                  // PK, per the agreed identifier decision
    'name'    => trim(preg_replace('/\s+/', ' ',
                  "{$this->first_name} {$this->middle_name} {$this->last_name}")),
    'email'   => $this->email,
    'role'    => $this->roles->first()?->name,   // real seeded role, not the example's "Staff"
    'actions' => ['activateUrl' => url("/api/activateRemovedUser/{$this->id}")],
];
```

- [ ] **Step 6: Write the controller**

`getAllRemovedUsers` nests `pagination` inside `data` alongside `items`. `activateRemovedUser` returns `data: {}` — an empty object, so use `new \stdClass()` rather than `[]`, which would serialise to `[]`.

Routes:

```php
Route::get('/getAllRemovedUsers',          [RemovedUserController::class, 'getAllRemovedUsers']);
Route::post('/activateRemovedUser/{id}',   [RemovedUserController::class, 'activateRemovedUser']);
```

- [ ] **Step 7: Bind, run**

Run: `php artisan test tests/Unit/Services/RemovedUserServiceTest.php`
Expected: PASS

- [ ] **Step 8: Checkpoint** — report, stop. **Do not commit.**

---

### Task 14: Finance — 3 stubbed endpoints

No DB reads. Every value is the contract's own, marked with a `TO-DO`.

**Files:**
- Create: `app/Interfaces/AdminInterfaces/FinanceServiceInterface.php`
- Create: `app/Services/FinanceService.php`
- Create: `app/Decorators/FinanceService/CachedFinanceService.php`
- Create: `app/Decorators/FinanceService/LoggedFinanceService.php`
- Create: `app/Http/Requests/EditSalaryRequest.php`
- Create: `app/Http/Controllers/Api/FinanceController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/FinanceServiceTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `getAllInvoices(int $perPage = 8): array`, `getSalaries(array $filters): array`, `editSalary(int $employeeId, array $data): array` — all returning contract-shaped arrays

- [ ] **Step 1: Write the failing test**

```php
public function test_invoices_return_the_documented_contract_shape(): void
{
    $result = (new FinanceService())->getAllInvoices(8);

    $this->assertArrayHasKey('items', $result);
    $this->assertArrayHasKey('pagination', $result);
    $this->assertSame('INV-001', $result['items'][0]['invoiceId']);
    $this->assertSame(8, $result['pagination']['pageSize']);
}

public function test_edit_salary_echoes_the_submitted_amount(): void
{
    $result = (new FinanceService())->editSalary(15, ['amount' => 550, 'currency' => 'USD']);

    $this->assertSame(550, $result['amount']);
    $this->assertSame('USD', $result['currency']);
}
```

- [ ] **Step 2: Run and confirm it fails**

Run: `php artisan test tests/Unit/Services/FinanceServiceTest.php`
Expected: FAIL — class not found

- [ ] **Step 3: Write the interface and stubbed service**

```php
#[Override]
public function getAllInvoices(int $perPage = 8): array
{
    // TO-DO: until we make the table for the invoices sent by the accountant
    return [
        'items' => [
            ['invoiceId' => 'INV-001', 'date' => '2026-05-01T00:00:00Z', 'amount' => 1500,
             'currency' => 'USD', 'status' => 'Pending',
             'description' => 'Payment for course materials'],
            ['invoiceId' => 'INV-002', 'date' => '2026-05-04T00:00:00Z', 'amount' => 3000,
             'currency' => 'USD', 'status' => 'Approved',
             'description' => 'Monthly course installment.'],
            ['invoiceId' => 'INV-003', 'date' => '2026-05-05T00:00:00Z', 'amount' => 2500,
             'currency' => 'USD', 'status' => 'Rejected',
             'description' => 'Duplicate payment submission.'],
        ],
        // TO-DO: until we make the table for the invoices — real totals come from the query
        'pagination' => ['totalItems' => 115, 'pageSize' => $perPage,
                         'currentPage' => 1, 'totalPages' => 15],
    ];
}
```

`getSalaries` and `editSalary` follow the same pattern with the salary contract's values. `editSalary` echoes the submitted `amount`/`currency` back and stamps `lastUpdateDate` with `now()->toIso8601ZuluString()` so the response is at least self-consistent. Every stub carries a `TO-DO: until we make the table for (employee salaries)` comment.

- [ ] **Step 4: Write the decorators**

Identical shape to the others. Caching stubbed data buys nothing, but the pattern stays uniform for when the real tables land — note that in a comment.

- [ ] **Step 5: Write the FormRequest, resources and controller**

```php
// EditSalaryRequest
return [
    'amount'   => 'required|numeric|min:0',
    'currency' => 'required|string|size:3',
];
```

`getSalaries` also validates its query parameters (`page`, `limit`, `search`, `branchId`, `role`, `sortBy`) as `nullable`; they're accepted and ignored while the data is stubbed — note that in a comment too. `downloadUrl`/`previewUrl` and `editUrl` are built with `url()`.

Routes:

```php
Route::get('/getAllInvoices',        [FinanceController::class, 'getAllInvoices']);
Route::get('/getSalaries',           [FinanceController::class, 'getSalaries']);
Route::patch('/editSalary/{employeeId}', [FinanceController::class, 'editSalary']);
```

- [ ] **Step 6: Run**

Run: `php artisan test tests/Unit/Services/FinanceServiceTest.php`
Expected: PASS

- [ ] **Step 7: Checkpoint** — report, stop. **Do not commit.**

---

### Task 15: Unit tests for the remaining existing services

Completes the "every service has a unit test" requirement. Six services from before this slice still have none.

**Files:**
- Test: `tests/Unit/Services/AuthServiceTest.php`
- Test: `tests/Unit/Services/CourseServiceTest.php`
- Test: `tests/Unit/Services/LanguageServiceTest.php`
- Test: `tests/Unit/Services/StudentServiceTest.php`
- Test: `tests/Unit/Services/SecretaryGetAllStudentsServiceTest.php`
- Test: `tests/Unit/Services/SecretaryViewStudentCardServiceTest.php`
- Test: `tests/Unit/Decorators/CachedLibraryFileServiceTest.php`
- Test: `tests/Unit/Decorators/CachedPlacementTestServiceTest.php`
- Test: `tests/Unit/Decorators/CachedProfileServiceTest.php`
- Test: `tests/Unit/Decorators/CachedInstituteServiceTest.php`
- Test: `tests/Unit/Decorators/CachedWorkingHoursServiceTest.php`
- Test: `tests/Unit/Decorators/CachedRemovedUserServiceTest.php`
- Test: `tests/Unit/Decorators/CachedFinanceServiceTest.php`

**Interfaces:**
- Consumes: everything built above
- Produces: nothing — this task only adds coverage

- [ ] **Step 1: Write the decorator tests first (they're true units)**

```php
public function test_write_methods_bust_the_cached_pages(): void
{
    Cache::put('placement_tests_version', 4);

    $inner = Mockery::mock(PlacementTestServiceInterface::class);
    $inner->shouldReceive('delete')->once()->with(7)->andReturn(true);

    (new CachedPlacementTestService($inner))->delete(7);

    $this->assertSame(5, Cache::get('placement_tests_version'));
}

public function test_reads_are_served_from_cache_on_the_second_call(): void
{
    $inner = Mockery::mock(PlacementTestServiceInterface::class);
    $inner->shouldReceive('getAllPaginated')->once()->andReturn(new LengthAwarePaginator([], 0, 10));

    $decorator = new CachedPlacementTestService($inner);
    $decorator->getAllPaginated(10);
    $decorator->getAllPaginated(10);   // must NOT hit the inner service again
}
```

The `->once()` expectation is the whole point — it proves the cache is actually consulted.

Write one test class per `Cached*` decorator, all seven. The two paginated ones
(`PlacementTest`, `RemovedUser`) assert the version increments on write; the three single-object ones
(`Profile`, `Institute`, `WorkingHours`) assert `Cache::forget` on write by reading back a
pre-populated key; `LibraryFile` and `Finance` have no writes, so they only assert the cache-hit
behavior above.

- [ ] **Step 2: Run them**

Run: `php artisan test tests/Unit/Decorators`
Expected: PASS

- [ ] **Step 3: Write the six service tests**

One meaningful assertion per public method — for example `AuthService::login` returns a token for valid credentials, `null` for a wrong password, and `null` for `is_active = false`; `LanguageService::deleteLanguage` throws when courses are attached; `StudentService::blacklistStudent` writes a `student_blacklists` row.

`SecretaryGetAllStudentsService` needs care: it uses `DB::table('users')->join('students'...)` and selects `students.student_code`, so the test must seed a student with a code. Assert the returned array is keyed `student-1`, `student-2`, … and carries `next_student_page_URL`.

- [ ] **Step 4: Run the complete suite on both drivers**

Run: `php artisan test`
Run: `DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test`
Expected: PASS on both. Any MySQL-only SQL that surfaces is a bug to report, not to work around.

- [ ] **Step 5: Final checkpoint**

Report the full suite result and the list of every file created or modified across all 15 tasks. **Do not commit** — hand the working tree to the user.

---

## Deferred / not built

- `6-Tasks` (6 endpoints) — no tables; the model spans Admin, Secretary and Teacher
- `9-Reports` — no documented requests
- Change Password + Enter OTP — no OTP storage, no WhatsApp provider
- A "remove user" endpoint — undocumented; only listing and reactivation exist
- Role/permission enforcement — every route is `auth:sanctum` only

## Known defects left untouched

Reported but not approved for fixing:

1. `StudentController.php:66` — checks `'admin'`, seeder creates `'Admin'`; fails on SQLite in CI
2. `routes/api.php:70-73` — three Secretary routes with `auth:sanctum` commented out
3. `SecretaryGetAllStudentsService.php:21` — `users.first_name as full_name` returns only the first name

Fixed and no longer outstanding: `OperatingHour::$fillable` (2026-08-02), plus the three approved
fixes carried out in Task 1.
