# Student Role API Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the 21-endpoint Student API surface from the frontend CDC — routes, controllers, interfaces, decorated services, requests, resources, seeders and tests — without touching a single migration.

**Architecture:** Controller → FormRequest → Interface → Service → Resource, matching the Admin surface. Seven domain services in `app/Services/Student/`, each bound in `AppServiceProvider` as `Logged(Cached(Base))` using hand-assembled decorators from `app/Decorators/`. Branch scoping is resolved from `student_course.branch_id` and applied explicitly in every service, because `BelongsToBranch` silently no-ops for a student (they have no `employee` row).

**Tech Stack:** Laravel 10, PHP 8.1+, Sanctum, Redis/array cache, MySQL locally + SQLite in CI, PHPUnit, Mockery.

## Global Constraints

- **Never edit a migration.** Migrations are the absolute source of truth; models bend to them.
- **No new middleware.** Every route goes inside the existing `Route::middleware('auth:sanctum')` group in `routes/api.php`.
- Response envelope is `{ status, message, data }` — never `success`.
- All keys inside `data`, and all request payload keys, are `snake_case`.
- Routes are kebab-case under an `/api/v1/` prefix.
- Every service is bound as `Logged(Cached(Base))`. Add caching or logging by adding a decorator layer, never by editing a base service.
- Cache TTL is `3600` and keys are flat strings. No Redis tags.
- Any value with no table behind it is hardcoded with `// TODO: Calculate dynamically later` beside it.
- Never write MySQL-only SQL — CI runs on SQLite.
- Run PHP through Docker: `docker compose exec -T laravel.test php ...`. There is no `php` on the host.
- Format with `./vendor/bin/pint` before committing.

## File Structure

**Created (new):**

| Path | Responsibility |
|---|---|
| `app/Traits/ResolvesStudentContext.php` | Resolves the authenticated student + their branch; the 403/422 responses |
| `app/Interfaces/StudentInterfaces/*.php` | 7 interfaces, one per domain |
| `app/Services/Student/*.php` | 7 base services — the only place Eloquent is touched |
| `app/Decorators/Student*Service/{Cached,Logged}*.php` | 14 decorators |
| `app/Http/Controllers/Api/Student/*.php` | 7 controllers, `Api\Student\` namespace |
| `app/Http/Requests/Student/*.php` | 11 FormRequests |
| `app/Http/Resources/Student/*.php` | 16 JsonResources |
| `database/seeders/*.php` | ~25 new seeders covering 31 tables |
| `tests/Unit/Services/Student/*.php`, `tests/Unit/Decorators/*.php`, `tests/Feature/Student/*.php` | Tests |

**Modified:**

| Path | Change |
|---|---|
| `app/Models/*.php` | PSR-4 renames, trait/fillable reconciliation, new relations, `full_name` accessor |
| `app/Providers/AppServiceProvider.php:65-152` | 7 new bindings |
| `routes/api.php:24-87` | 21 new routes inside the auth group |
| `database/seeders/DatabaseSeeder.php:11-39` | Extend the chain |
| `database/seeders/SessionsSeeder.php` | Currently an empty stub — fill it in |
| `database/seeders/StudentCourseSeeder.php` | Set `ended` and `total_attended_sessions` |
| `database/factories/StudentFactory.php` | Remove the non-existent `governorate_id` |

Controllers live in `Api\Student\` because `Api\StudentController` is already the Admin student-management controller. Requests and Resources get `Student/` subfolders for the same reason — `app/Http/Resources/StudentResource.php` already exists and is the Admin one.

---

### Task 1: Reconcile the model layer with the migrations

Nothing else can run until `TeacherWorkHourSchedule` autoloads and `Teacher` stops emitting SQL for a column that does not exist.

**Files:**
- Rename: `app/Models/ReservationsFine.php` → `app/Models/ReservationFine.php`
- Rename: `app/Models/TeachersSessionsPrice.php` → `app/Models/TeacherSessionPrice.php`
- Rename: `app/Models/TeachersWorkHoursSchedule.php` → `app/Models/TeacherWorkHourSchedule.php`
- Modify: `app/Models/Teacher.php`, `app/Models/Course.php`, `app/Models/Student.php`, `app/Models/User.php`, `app/Models/StudentCourse.php`, `app/Models/StudentSessionReservation.php`, `app/Models/Holiday.php`, `app/Models/Announcement.php`, `app/Models/LibraryFile.php`, `app/Models/libraryDirectory.php`, `app/Models/MonthlyTeacherQuota.php`
- Test: `tests/Unit/Models/ModelSchemaConsistencyTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: `App\Models\TeacherWorkHourSchedule`, `App\Models\ReservationFine`, `App\Models\TeacherSessionPrice` (autoloadable); `User::getFullNameAttribute(): string` exposed as `$user->full_name`; relations `Student::studentCourses()`, `Student::alerts()`, `Student::certificateRequests()`, `Student::internationalExamRequests()`, `Course::quizQuestions()`, `StudentCourse::reservations()`, `StudentCourse::certificateRequests()`, `StudentSessionReservation::studentCourse()`, `StudentSessionReservation::summary()`, `User::preference()`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Models/ModelSchemaConsistencyTest.php`:

```php
<?php
namespace Tests\Unit\Models;

use App\Models\Course;
use App\Models\ReservationFine;
use App\Models\Student;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherSessionPrice;
use App\Models\TeacherWorkHourSchedule;
use App\Models\User;
use App\Traits\BelongsToBranch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ModelSchemaConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /** The three files whose class name did not match their filename, so PSR-4 could not load them. */
    public function test_previously_unloadable_models_now_autoload(): void
    {
        $this->assertTrue(class_exists(ReservationFine::class));
        $this->assertTrue(class_exists(TeacherSessionPrice::class));
        $this->assertTrue(class_exists(TeacherWorkHourSchedule::class));
    }

    /** A model may only mass-assign columns that actually exist. */
    public function test_fillable_columns_all_exist_on_their_table(): void
    {
        foreach ([Course::class, Teacher::class, Student::class, StudentSessionReservation::class] as $class) {
            $model = new $class();
            foreach ($model->getFillable() as $column) {
                $this->assertTrue(
                    Schema::hasColumn($model->getTable(), $column),
                    "{$class} declares fillable '{$column}' but {$model->getTable()} has no such column"
                );
            }
        }
    }

    /** BelongsToBranch emits `where <table>.branch_id = ?`, so the column must exist. */
    public function test_models_using_the_branch_trait_have_a_branch_id_column(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');
            if (! class_exists($class)) {
                continue;
            }
            if (! in_array(BelongsToBranch::class, class_uses_recursive($class), true)) {
                continue;
            }
            $model = new $class();
            $this->assertTrue(
                Schema::hasColumn($model->getTable(), 'branch_id'),
                "{$class} uses BelongsToBranch but {$model->getTable()} has no branch_id column"
            );
        }
    }

    public function test_user_exposes_a_full_name_built_from_its_three_columns(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Omar', 'middle_name' => 'Khaled', 'last_name' => 'Alhadi',
        ]);

        $this->assertSame('Omar Khaled Alhadi', $user->full_name);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Models/ModelSchemaConsistencyTest.php`
Expected: FAIL — `ReservationFine` class does not exist, `Teacher` declares fillable `branch_id` with no such column, `full_name` is null.

- [ ] **Step 3: Rename the three model files**

```bash
git mv "app/Models/ReservationsFine.php" "app/Models/ReservationFine.php"
git mv "app/Models/TeachersSessionsPrice.php" "app/Models/TeacherSessionPrice.php"
git mv "app/Models/TeachersWorkHoursSchedule.php" "app/Models/TeacherWorkHourSchedule.php"
docker compose exec -T laravel.test composer dump-autoload
```

File contents are unchanged — the class names inside were already `ReservationFine`, `TeacherSessionPrice` and `TeacherWorkHourSchedule`, and each already resolves to the correct table by Laravel's convention.

- [ ] **Step 4: Strip the impossible branch scope from `Teacher`**

`app/Models/Teacher.php` — the `teachers` table has only `id`, `employee_id`, `deleted_at`, `created_at`, `updated_at`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Teacher extends Model
{
    // NO BelongsToBranch: `teachers` has no branch_id column, so the global scope
    // emitted `where teachers.branch_id = ?` and failed at the database on every
    // authenticated query. Teacher scoping goes through teacher_courses.branch_id,
    // which is a real column and carries the trait.
    use HasFactory, SoftDeletes;

    protected $fillable = ['employee_id'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function lessonPlan()
    {
        return $this->hasMany(LessonPlan::class);
    }

    public function courses()
    {
        return $this->belongsToMany(Course::class, 'teacher_courses')
                    ->using(TeacherCourse::class)
                    ->withPivot('branch_id')
                    ->withTimestamps();
    }

    public function sessionPrices()
    {
        return $this->hasMany(TeacherSessionPrice::class);
    }

    public function workHourSchedules(): HasMany
    {
        return $this->hasMany(TeacherWorkHourSchedule::class, 'teacher_id');
    }

    public function payrolls(): HasMany
    {
        return $this->hasMany(TeacherPayroll::class, 'teacher_id');
    }
}
```

- [ ] **Step 5: Correct `Course` to match its migration**

`app/Models/Course.php` — replace the `use` block, `$fillable` and `$casts`, and add the quiz relation. Everything below `students()` stays as it is:

```php
<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Course extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch;

    // Mirrors 2026_07_15_000014_create_courses_table exactly. The previous list named
    // 'level', 'language' and 'price', none of which are columns.
    protected $fillable = [
        'course_name', 'branch_id', 'language_id', 'level_id', 'description',
        'price_in_dollar', 'price_in_new_syp', 'duration', 'session_count', 'contract',
    ];

    // No cast for 'level': the column is level_id, a foreign key to `levels`.

    public function quizQuestions(): HasMany
    {
        return $this->hasMany(QuizQuestion::class);
    }

    public function sessionRenewRequests(): HasMany
    {
        return $this->hasMany(CourseSessionRenewRequest::class);
    }
```

Delete the `use App\Enums\CourseLevel;` import and the `protected $casts = ['level' => CourseLevel::class];` line.

- [ ] **Step 6: Add the `full_name` accessor and preference relation to `User`**

In `app/Models/User.php`, after the `$casts` block:

```php
    /**
     * `users` has no name column — only first/middle/last. PayrollService and the
     * payroll blade both read `->name` and get null. Everything new uses this.
     */
    public function getFullNameAttribute(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name, $this->middle_name, $this->last_name,
        ])));
    }

    public function preference()
    {
        return $this->hasOne(UserPreference::class);
    }
```

- [ ] **Step 7: Add the branch trait where the column exists, and the student relations**

`app/Models/Holiday.php` — add `use App\Traits\BelongsToBranch;` at the top, `use BelongsToBranch;` in the class body, and `branch_id` to `$fillable`:

```php
    use BelongsToBranch;

    // branch_id is NULLABLE here: a null row is an institute-wide holiday. The trait's
    // `where branch_id = X` excludes NULL, so any query that needs global holidays must
    // call withoutGlobalScopes() and filter by hand (see StudentSessionService).
    protected $fillable = ['branch_id', 'holiday_name', 'start_date', 'end_date', 'description'];
```

`app/Models/Announcement.php`, `app/Models/LibraryFile.php`, `app/Models/libraryDirectory.php`, `app/Models/MonthlyTeacherQuota.php` — each already lists `branch_id` in `$fillable`; add the import and `use BelongsToBranch;` to the class body. Announcement gets the same nullable-column comment as Holiday.

`app/Models/StudentCourse.php` — add the trait, a `$fillable`, and the relations:

```php
use App\Traits\BelongsToBranch;

class StudentCourse extends Pivot
{
    use BelongsToBranch;

    protected $table = 'student_course';

    public $incrementing = true;

    public $timestamps = true;

    protected $fillable = [
        'student_id', 'course_id', 'branch_id', 'start_date',
        'ended', 'paid', 'total_price', 'total_attended_sessions',
    ];

    public function reservations()
    {
        return $this->hasMany(StudentSessionReservation::class, 'student_course_id');
    }

    public function certificateRequests()
    {
        return $this->hasMany(StudentCertificateRequest::class, 'student_course_id');
    }
```

`app/Models/StudentSessionReservation.php` — drop `teacher_id` (no such column), add casts and relations:

```php
    protected $fillable = [
        'lesson_plan_id', 'student_course_id', 'session_date',
        'dual_session', 'is_fixed', 'session_type', 'attended', 'session_content',
    ];

    protected $casts = [
        'session_date'  => 'datetime',
        'dual_session'  => 'boolean',
        'is_fixed'      => 'boolean',
    ];

    public function studentCourse()
    {
        return $this->belongsTo(StudentCourse::class, 'student_course_id');
    }

    public function summary()
    {
        return $this->hasOne(StudentSessionSummary::class, 'student_session_reservation_id');
    }
```

`app/Models/Student.php` — delete the unused `use App\Traits\BelongsToBranch;` import (`students` has no `branch_id`) and add:

```php
    public function studentCourses()
    {
        return $this->hasMany(StudentCourse::class, 'student_id');
    }

    public function alerts()
    {
        return $this->hasMany(StudentAlert::class);
    }

    public function certificateRequests()
    {
        return $this->hasManyThrough(
            StudentCertificateRequest::class, StudentCourse::class,
            'student_id', 'student_course_id', 'id', 'id'
        );
    }

    public function internationalExamRequests()
    {
        return $this->hasMany(StudentInternationalExamRequest::class);
    }
```

- [ ] **Step 8: Make `Course::factory()` usable in tests**

Every later task's tests call `Course::factory()`. Today it dereferences
`Language::inRandomOrder()->first()->id` with no null guard, so it fatals on an empty
database, and `Level::factory()` does not exist at all.

`database/factories/CourseFactory.php` — delete the unused `use App\Enums\CourseLevel;`
import and make the two lookups null-safe:

```php
            'language_id' => Language::inRandomOrder()->first()?->id ?? Language::factory(),
            'level_id'    => Level::inRandomOrder()->first()?->id ?? Level::factory(),
```

Create `database/factories/LevelFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\Level;
use Illuminate\Database\Eloquent\Factories\Factory;

class LevelFactory extends Factory
{
    protected $model = Level::class;

    public function definition(): array
    {
        // `levels.name` is unique()
        return ['name' => 'Level ' . fake()->unique()->numberBetween(1, 100000)];
    }
}
```

`app/Models/Level.php` — it has no `$fillable` at all, so `Level::factory()` mass-assigns
nothing and hits the `name` NOT NULL constraint:

```php
    use HasFactory;

    protected $fillable = ['name'];
```

`app/Models/TeacherCourse.php` — its `$fillable` is commented out, which blocks the
`enrol` write in Task 7. Uncomment it:

```php
    protected $fillable = ['teacher_id', 'course_id', 'branch_id'];
```

- [ ] **Step 9: Run the test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Models/ModelSchemaConsistencyTest.php`
Expected: PASS, 4 tests.

- [ ] **Step 10: Confirm a Course can be built from nothing**

Run:
```bash
docker compose exec -T laravel.test php artisan tinker --execute="\App\Models\Course::factory()->create() && print('ok');"
```
Expected: `ok`. This is the smoke test for Step 8 — if it throws, no later task's tests can run.

- [ ] **Step 11: Run the whole suite to catch regressions**

Run: `docker compose exec -T laravel.test php artisan test`
Expected: PASS. The `Course` fillable change is the risky one — if `CourseSeeder`, `CourseFactory` or `CourseServiceTest` mass-assigned `level`/`language`/`price`, they now silently drop those keys. Fix any failure by using the real column names (`level_id`, `language_id`, `price_in_dollar`).

- [ ] **Step 12: Commit**

```bash
./vendor/bin/pint app/Models database/factories
git add app/Models database/factories tests/Unit/Models/ModelSchemaConsistencyTest.php
git commit -m "fix: reconcile models with their migrations

- rename 3 model files so PSR-4 can autoload them
- drop BelongsToBranch from Teacher (teachers has no branch_id)
- correct Course fillable; drop the cast on a non-existent column
- add the branch trait where the column exists
- add User::full_name and the student-side relations"
```

---

### Task 2: Student context resolution

**Files:**
- Create: `app/Traits/ResolvesStudentContext.php`
- Modify: `database/factories/StudentFactory.php`
- Test: `tests/Unit/Traits/ResolvesStudentContextTest.php`

**Interfaces:**
- Consumes: `Student::studentCourses()` from Task 1.
- Produces: trait methods used by all 7 controllers —
  `resolveStudent(Request $request): ?Student`,
  `resolveStudentBranchId(Student $student): ?int`,
  `notAStudentResponse(): JsonResponse` (403),
  `notEnrolledResponse(): JsonResponse` (422).

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Traits/ResolvesStudentContextTest.php`:

```php
<?php
namespace Tests\Unit\Traits;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use App\Traits\ResolvesStudentContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ResolvesStudentContextTest extends TestCase
{
    use RefreshDatabase;

    private object $subject;

    protected function setUp(): void
    {
        parent::setUp();

        // An anonymous class is the cheapest way to exercise a trait in isolation.
        $this->subject = new class {
            use ResolvesStudentContext {
                resolveStudent as public;
                resolveStudentBranchId as public;
                notAStudentResponse as public;
                notEnrolledResponse as public;
            }
        };
    }

    public function test_returns_null_when_the_user_has_no_student_profile(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => User::factory()->create());

        $this->assertNull($this->subject->resolveStudent($request));
    }

    public function test_resolves_the_student_profile_of_the_authenticated_user(): void
    {
        $user    = User::factory()->create();
        $student = Student::factory()->create(['user_id' => $user->id]);

        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        $this->assertSame($student->id, $this->subject->resolveStudent($request)->id);
    }

    public function test_branch_comes_from_the_most_recent_enrolment(): void
    {
        $student = Student::factory()->create();
        $first   = Branch::factory()->create();
        $latest  = Branch::factory()->create();

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => $first->id,
            'course_id'  => Course::factory()->create(['branch_id' => $first->id])->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 100,
        ]);
        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => $latest->id,
            'course_id'  => Course::factory()->create(['branch_id' => $latest->id])->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 100,
        ]);

        $this->assertSame($latest->id, $this->subject->resolveStudentBranchId($student));
    }

    public function test_branch_is_null_for_a_student_with_no_enrolment(): void
    {
        $this->assertNull($this->subject->resolveStudentBranchId(Student::factory()->create()));
    }

    public function test_the_two_refusal_responses_carry_the_documented_codes(): void
    {
        $this->assertSame(403, $this->subject->notAStudentResponse()->getStatusCode());
        $this->assertSame(422, $this->subject->notEnrolledResponse()->getStatusCode());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Traits/ResolvesStudentContextTest.php`
Expected: FAIL — `App\Traits\ResolvesStudentContext` not found.

- [ ] **Step 3: Fix the broken StudentFactory**

`database/factories/StudentFactory.php` — `students` has no `governorate_id` column, and `student_code` is `unique()` and not nullable:

```php
<?php

namespace Database\Factories;

use App\Models\Area;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class StudentFactory extends Factory
{
    protected $model = Student::class;

    public function definition(): array
    {
        return [
            'user_id'           => User::factory(),
            'student_code'      => 'ST-' . fake()->unique()->numerify('####-####'),
            'residence_area_id' => Area::inRandomOrder()->first()?->id ?? Area::factory(),
        ];
    }
}
```

- [ ] **Step 4: Write the trait**

Create `app/Traits/ResolvesStudentContext.php`:

```php
<?php

namespace App\Traits;

use App\Models\Student;
use App\Models\StudentCourse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * BelongsToBranch filters on the authenticated user's employee.branch_id. A student has
 * no employee row, so for every student request the trait finds no employee, applies no
 * WHERE, and returns every branch's rows. `students` has no branch_id column and no
 * migration may be added, so the branch is derived from the student's latest enrolment.
 *
 * Consequence: student services filter branch_id EXPLICITLY. They never rely on the scope.
 */
trait ResolvesStudentContext
{
    protected function resolveStudent(Request $request): ?Student
    {
        return $request->user()?->student;
    }

    /** Null for a student who has not enrolled in anything yet. */
    protected function resolveStudentBranchId(Student $student): ?int
    {
        return StudentCourse::withoutGlobalScopes()
            ->where('student_id', $student->id)
            ->orderByDesc('id')
            ->value('branch_id');
    }

    protected function notAStudentResponse(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Unauthorized. Your account is not a student account.',
        ], 403);
    }

    protected function notEnrolledResponse(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'You are not enrolled in any course yet.',
        ], 422);
    }
}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Traits/ResolvesStudentContextTest.php`
Expected: PASS, 5 tests.

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint app/Traits database/factories
git add app/Traits/ResolvesStudentContext.php database/factories/StudentFactory.php tests/Unit/Traits
git commit -m "feat: resolve student branch from the latest enrolment

students has no branch_id and no migration may be added, so the branch
comes from student_course. Also drops a non-existent governorate_id from
StudentFactory."
```

---

### Task 3: Seeders — the tables the Student API reads

Twelve tables, plus two existing seeders that are broken or empty. Without this, every new endpoint returns `[]`.

**Files:**
- Create: `database/seeders/TeacherCourseSeeder.php`, `TeacherWorkHourScheduleSeeder.php`, `HolidaySeeder.php`, `QuizSeeder.php`, `StudentAlertSeeder.php`, `StudentSessionSummarySeeder.php`, `StudentCertificateRequestSeeder.php`, `CourseSessionRenewRequestSeeder.php`, `StudentInternationalExamRequestSeeder.php`, `UserPreferenceSeeder.php`, `FinalExamAppointmentSeeder.php`
- Modify: `database/seeders/SessionsSeeder.php` (currently an empty loop), `database/seeders/StudentCourseSeeder.php`, `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/Seeders/StudentDataSeedingTest.php`

**Interfaces:**
- Consumes: the Task 1 models.
- Produces: a seeded database where `student_course` has both ended and active rows, `student_session_reservations` is non-empty, and every student-facing table has rows.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Seeders/StudentDataSeedingTest.php`:

```php
<?php
namespace Tests\Feature\Seeders;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentDataSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_student_facing_table_is_populated(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        foreach ([
            'student_session_reservations', 'teacher_courses', 'teacher_work_hour_schedules',
            'holidays', 'quiz_questions', 'quiz_question_answers', 'student_alerts',
            'student_session_summaries', 'student_certificate_requests',
            'course_session_renew_requests', 'student_international_exam_requests',
            'user_preferences', 'final_exam_appointments',
        ] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} was not seeded");
        }
    }

    public function test_enrolments_include_both_finished_and_active_courses(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $this->assertGreaterThan(0, DB::table('student_course')->where('ended', true)->count(),
            'courses-completed would return an empty list');
        $this->assertGreaterThan(0, DB::table('student_course')->where('ended', false)->count(),
            'my-courses would return an empty list');
    }

    public function test_holidays_include_an_institute_wide_row(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $this->assertGreaterThan(0, DB::table('holidays')->whereNull('branch_id')->count(),
            'the nullable branch_id path is never exercised without one');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Seeders/StudentDataSeedingTest.php`
Expected: FAIL — `student_session_reservations was not seeded`.

- [ ] **Step 3: Give existing enrolments a finished/active split and real attendance**

`database/seeders/StudentCourseSeeder.php` — inside the inner `foreach`, replace the appended array with:

```php
                // Roughly a third are finished so courses-completed has rows to return.
                $ended = rand(1, 3) === 1;

                $student_courses[] = [
                    'student_id'              => $enrolledStudent,
                    'course_id'               => $course,
                    'branch_id'               => $branchId,
                    'start_date'              => $now->copy()->subMonths(rand(1, 8)),
                    'ended'                   => $ended,
                    'paid'                    => rand(100, 1000),
                    'total_price'             => rand(1000, 10000),
                    'total_attended_sessions' => $ended ? 25 : rand(0, 20),
                    'created_at'              => $now,
                    'updated_at'              => $now,
                ];
```

Note `rand(100.0, 1000.0)` in the current file is `rand(100, 1000)` — PHP casts the floats to int anyway, so this is only tidying.

- [ ] **Step 4: Fill in the empty SessionsSeeder**

`database/seeders/SessionsSeeder.php` is currently a `foreach` with an empty body, so the table has never had a row:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SessionsSeeder extends Seeder
{
    public function run(): void
    {
        $lessonPlanIds    = DB::table('lesson_plans')->pluck('id');
        $studentCourseIds = DB::table('student_course')->pluck('id');

        if ($lessonPlanIds->isEmpty() || $studentCourseIds->isEmpty()) {
            $this->command->warn('No lesson plans or enrolments found. Skipping Sessions seeding.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($studentCourseIds as $studentCourseId) {
            // 6 past sessions with a real attendance record, 2 upcoming ones.
            for ($i = 6; $i >= 1; $i--) {
                $rows[] = [
                    'lesson_plan_id'    => $lessonPlanIds->random(),
                    'student_course_id' => $studentCourseId,
                    'session_date'      => $now->copy()->subDays($i * 3),
                    'dual_session'      => 0,
                    'is_fixed'          => 1,
                    'session_type'      => $i % 2 === 0 ? 'virtual' : 'on-site',
                    'attended'          => $i === 3 ? 'absent' : 'attended',
                    'session_content'   => 'Session content placeholder',
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ];
            }

            foreach ([2, 5] as $daysAhead) {
                $rows[] = [
                    'lesson_plan_id'    => $lessonPlanIds->random(),
                    'student_course_id' => $studentCourseId,
                    'session_date'      => $now->copy()->addDays($daysAhead),
                    'dual_session'      => 0,
                    'is_fixed'          => 0,
                    'session_type'      => 'virtual',
                    // The enum has no "scheduled" state, so an unheld session is stored
                    // as 'absent' and the API derives its display status from session_date.
                    'attended'          => 'absent',
                    'session_content'   => null,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ];
            }
        }

        // Chunked: one insert of ~8 rows per enrolment exceeds SQLite's variable limit.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_session_reservations')->insert($chunk);
        }
    }
}
```

- [ ] **Step 5: Write the eleven new student-facing seeders**

`database/seeders/TeacherCourseSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherCourseSeeder extends Seeder
{
    public function run(): void
    {
        $teachers = DB::table('teachers')->pluck('id');
        $courses  = DB::table('courses')->pluck('branch_id', 'id');

        if ($teachers->isEmpty() || $courses->isEmpty()) {
            $this->command->warn('No teachers or courses found. Skipping TeacherCourse seeding.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($courses as $courseId => $branchId) {
            // Two instructors per course, matching the CDC's Featured Courses example.
            foreach ($teachers->random(min(2, $teachers->count()))->all() as $teacherId) {
                $rows[] = [
                    'teacher_id' => $teacherId,
                    'course_id'  => $courseId,
                    'branch_id'  => $branchId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('teacher_courses')->insert($chunk);
        }
    }
}
```

`database/seeders/TeacherWorkHourScheduleSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\DayOfWeek;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherWorkHourScheduleSeeder extends Seeder
{
    public function run(): void
    {
        // teacher_courses carries branch_id; `teachers` itself has no branch column.
        $teacherBranches = DB::table('teacher_courses')
            ->select('teacher_id', 'branch_id')->distinct()->get();

        if ($teacherBranches->isEmpty()) {
            $this->command->warn('No teacher_courses found. Skipping work hour schedules.');

            return;
        }

        $now  = now();
        $rows = [];

        $workingDays = [
            DayOfWeek::SUNDAY->value, DayOfWeek::MONDAY->value, DayOfWeek::TUESDAY->value,
            DayOfWeek::WEDNESDAY->value, DayOfWeek::THURSDAY->value,
        ];

        foreach ($teacherBranches as $row) {
            foreach ($workingDays as $day) {
                $rows[] = [
                    'branch_id'  => $row->branch_id,
                    'teacher_id' => $row->teacher_id,
                    'day'        => $day,
                    'start_hour' => '08:00:00',
                    'end_hour'   => '16:00:00',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('teacher_work_hour_schedules')->insert($chunk);
        }
    }
}
```

`database/seeders/HolidaySeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HolidaySeeder extends Seeder
{
    public function run(): void
    {
        $now  = now();
        $rows = [
            // branch_id null = institute-wide. instructor-schedule must still see these,
            // which is why it queries holidays withoutGlobalScopes().
            ['branch_id' => null, 'holiday_name' => 'Independence Day',
             'start_date' => $now->copy()->addDays(15)->toDateString(),
             'end_date' => $now->copy()->addDays(15)->toDateString(),
             'description' => 'National holiday', 'created_at' => $now, 'updated_at' => $now],
            ['branch_id' => null, 'holiday_name' => 'New Year',
             'start_date' => $now->copy()->addDays(20)->toDateString(),
             'end_date' => $now->copy()->addDays(21)->toDateString(),
             'description' => 'Institute closed', 'created_at' => $now, 'updated_at' => $now],
        ];

        foreach (DB::table('branches')->pluck('id') as $branchId) {
            $rows[] = ['branch_id' => $branchId, 'holiday_name' => 'Branch Maintenance',
                       'start_date' => $now->copy()->addDays(25)->toDateString(),
                       'end_date' => $now->copy()->addDays(25)->toDateString(),
                       'description' => 'Branch closed for maintenance',
                       'created_at' => $now, 'updated_at' => $now];
        }

        DB::table('holidays')->insert($rows);
    }
}
```

`database/seeders/QuizSeeder.php` — questions and their answers together, because an answer row is meaningless without its question:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QuizSeeder extends Seeder
{
    /** Mirrors the CDC's Get Exam Questions example so the response is recognisable. */
    private const BANK = [
        ['Identify the correct conditional structure for a hypothetical past situation.',
         ['had have', 'had had', 'would have had', 'had'], 1],
        ['Choose the word that best completes the sentence to convey a sense of purity.',
         ['Murky', 'Pristine', 'Stagnant', 'Turbid'], 1],
        ['Which sentence uses the present perfect continuous correctly?',
         ['I am working here for years', 'I have been working here for years',
          'I work here since years', 'I had work here for years'], 1],
        ['Select the correct passive form of "The teacher corrected the essays".',
         ['The essays corrected', 'The essays were corrected',
          'The essays have correct', 'The essays was corrected'], 1],
    ];

    public function run(): void
    {
        $courses = DB::table('courses')->pluck('branch_id', 'id');

        if ($courses->isEmpty()) {
            $this->command->warn('No courses found. Skipping Quiz seeding.');

            return;
        }

        $now = now();

        foreach ($courses as $courseId => $branchId) {
            foreach (self::BANK as [$question, $options, $correctIndex]) {
                $questionId = DB::table('quiz_questions')->insertGetId([
                    'course_id'  => $courseId,
                    'branch_id'  => $branchId,
                    'question'   => $question,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $answers = [];
                foreach ($options as $index => $option) {
                    $answers[] = [
                        'quiz_question_id'  => $questionId,
                        'answer'            => $option,
                        'is_correct_answer' => $index === $correctIndex,
                        'created_at'        => $now,
                        'updated_at'        => $now,
                    ];
                }

                DB::table('quiz_question_answers')->insert($answers);
            }
        }
    }
}
```

`database/seeders/StudentAlertSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentAlertSeeder extends Seeder
{
    private const ALERTS = [
        'Your Advanced French Phonetics class starts in 5 minutes. Join the virtual classroom now.',
        'The laboratory session originally scheduled for Tuesday has been moved to Thursday at 3:00 PM.',
        'Professor Arnold left a comment on your "Written Expression" assignment.',
        'Your certificate of completion is now available for collection.',
    ];

    public function run(): void
    {
        // student_course is the only place a student's branch is recorded.
        $enrolments = DB::table('student_course')
            ->select('student_id', 'branch_id')->distinct()->get();

        if ($enrolments->isEmpty()) {
            $this->command->warn('No enrolments found. Skipping StudentAlert seeding.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($enrolments as $index => $enrolment) {
            foreach (self::ALERTS as $offset => $alert) {
                $rows[] = [
                    'student_id' => $enrolment->student_id,
                    'branch_id'  => $enrolment->branch_id,
                    'alert'      => $alert,
                    // Half read, half unread, so the read_at index gets exercised.
                    'read_at'    => $offset % 2 === 0 ? null : $now->copy()->subHours($offset),
                    'created_at' => $now->copy()->subHours($offset + 1),
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_alerts')->insert($chunk);
        }
    }
}
```

`database/seeders/StudentSessionSummarySeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentSessionSummarySeeder extends Seeder
{
    public function run(): void
    {
        // Only past sessions get a summary. The reservation carries student_course_id,
        // which carries branch_id — the summary table denormalises branch_id itself.
        $reservations = DB::table('student_session_reservations as r')
            ->join('student_course as sc', 'sc.id', '=', 'r.student_course_id')
            ->where('r.session_date', '<', now())
            ->select('r.id', 'sc.branch_id')
            ->limit(400)
            ->get();

        if ($reservations->isEmpty()) {
            $this->command->warn('No past sessions found. Skipping session summaries.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($reservations as $reservation) {
            $rows[] = [
                'student_session_reservation_id' => $reservation->id,
                'branch_id'                      => $reservation->branch_id,
                'summary'                        => 'In this session, we covered advanced terminology '
                    . 'related to negotiations, project management, and client communication strategies.',
                'created_at'                     => $now,
                'updated_at'                     => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_session_summaries')->insert($chunk);
        }
    }
}
```

`database/seeders/StudentCertificateRequestSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\CertificateRequestStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentCertificateRequestSeeder extends Seeder
{
    public function run(): void
    {
        // A certificate only makes sense for a finished course.
        $finished = DB::table('student_course')->where('ended', true)
            ->select('id', 'branch_id')->limit(200)->get();

        if ($finished->isEmpty()) {
            $this->command->warn('No completed enrolments found. Skipping certificate requests.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($finished as $enrolment) {
            $rows[] = [
                'student_course_id' => $enrolment->id,
                'branch_id'         => $enrolment->branch_id,
                'price'             => 25000,
                'status'            => CertificateRequestStatus::RECEIVED->value,
                'paid_at'           => $now->copy()->subDays(10),
                'delivered_at'      => $now->copy()->subDays(5),
                'created_at'        => $now->copy()->subDays(12),
                'updated_at'        => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_certificate_requests')->insert($chunk);
        }
    }
}
```

`database/seeders/CourseSessionRenewRequestSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\SessionRenewRequestStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CourseSessionRenewRequestSeeder extends Seeder
{
    public function run(): void
    {
        $enrolments = DB::table('student_course')->where('ended', false)
            ->select('id', 'branch_id')->limit(150)->get();

        if ($enrolments->isEmpty()) {
            $this->command->warn('No active enrolments found. Skipping renew requests.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($enrolments as $enrolment) {
            $rows[] = [
                'student_course_id'       => $enrolment->id,
                'branch_id'               => $enrolment->branch_id,
                'renewal_sessions_count'  => 10,
                'price'                   => 150000,
                'status'                  => SessionRenewRequestStatus::ACCEPTED->value,
                'created_at'              => $now,
                'updated_at'              => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('course_session_renew_requests')->insert($chunk);
        }
    }
}
```

`database/seeders/StudentInternationalExamRequestSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\InternationalExamRequestStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentInternationalExamRequestSeeder extends Seeder
{
    public function run(): void
    {
        // This table keeps student_id AND course_id: course_id is the course itself,
        // not an enrolment, so the student is not derivable from it.
        $enrolments = DB::table('student_course')
            ->select('student_id', 'course_id', 'branch_id')->limit(120)->get();

        if ($enrolments->isEmpty()) {
            $this->command->warn('No enrolments found. Skipping international exam requests.');

            return;
        }

        $now      = now();
        $statuses = InternationalExamRequestStatus::values();
        $rows     = [];

        foreach ($enrolments as $index => $enrolment) {
            $rows[] = [
                'student_id' => $enrolment->student_id,
                'course_id'  => $enrolment->course_id,
                'branch_id'  => $enrolment->branch_id,
                'price'      => 500000,
                'status'     => $statuses[$index % count($statuses)],
                'notes'      => 'Requested through the student application.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('student_international_exam_requests')->insert($chunk);
        }
    }
}
```

`database/seeders/UserPreferenceSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\AppearanceMode;
use App\Enums\Locale;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserPreferenceSeeder extends Seeder
{
    public function run(): void
    {
        $userIds = DB::table('users')->whereNull('deleted_at')->pluck('id');

        if ($userIds->isEmpty()) {
            $this->command->warn('No users found. Skipping user preferences.');

            return;
        }

        $now         = now();
        $locales     = Locale::values();
        $appearances = AppearanceMode::values();
        $rows        = [];

        foreach ($userIds as $index => $userId) {
            $rows[] = [
                'user_id'    => $userId,                       // unique: one row per user
                'locale'     => $locales[$index % count($locales)],
                'appearance' => $appearances[$index % count($appearances)],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('user_preferences')->insert($chunk);
        }
    }
}
```

`database/seeders/FinalExamAppointmentSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FinalExamAppointmentSeeder extends Seeder
{
    public function run(): void
    {
        $enrolments  = DB::table('student_course')->where('ended', false)
            ->select('id', 'branch_id')->limit(100)->get();
        $secretaries = DB::table('employees')->pluck('id');

        if ($enrolments->isEmpty()) {
            $this->command->warn('No active enrolments found. Skipping final exam appointments.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($enrolments as $enrolment) {
            $rows[] = [
                'student_course_id' => $enrolment->id,
                'branch_id'         => $enrolment->branch_id,
                'secretary_id'      => $secretaries->isEmpty() ? null : $secretaries->random(),
                'scheduled_at'      => $now->copy()->addDays(rand(5, 30)),
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('final_exam_appointments')->insert($chunk);
        }
    }
}
```

- [ ] **Step 6: Wire them into the chain**

`database/seeders/DatabaseSeeder.php` — append after `LibraryFileSeeder::class`:

```php
            // 6. Student-facing data (Task 3)
            TeacherCourseSeeder::class,              // Depends on Teachers, Courses
            TeacherWorkHourScheduleSeeder::class,    // Depends on TeacherCourses (for branch_id)
            HolidaySeeder::class,                    // Depends on Branches
            QuizSeeder::class,                       // Depends on Courses
            StudentAlertSeeder::class,               // Depends on StudentCourse
            StudentSessionSummarySeeder::class,      // Depends on Sessions
            StudentCertificateRequestSeeder::class,  // Depends on ended StudentCourse
            CourseSessionRenewRequestSeeder::class,  // Depends on active StudentCourse
            StudentInternationalExamRequestSeeder::class,
            UserPreferenceSeeder::class,             // Depends on Users
            FinalExamAppointmentSeeder::class,       // Depends on StudentCourse, Employees
```

`SessionsSeeder` already runs before `LibraryDirectorySeeder`, and `StudentSessionSummarySeeder` depends on it, so ordering holds.

- [ ] **Step 7: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Seeders/StudentDataSeedingTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 8: Verify against the real database too**

Run: `docker compose exec -T laravel.test php artisan migrate:fresh --seed`
Expected: every seeder reports a duration, no `warn` lines about skipping.

- [ ] **Step 9: Commit**

```bash
./vendor/bin/pint database/seeders
git add database/seeders tests/Feature/Seeders
git commit -m "feat: seed the tables the Student API reads

Adds 11 seeders, fills in SessionsSeeder (which was an empty loop, so
student_session_reservations had never had a row), and splits enrolments
into finished/active so courses-completed returns data."
```

---

### Task 4: Seeders — finance and operations

Twelve tables, seven seeders (the financial cluster seeds together because a ledger row without a treasury is meaningless). None of these are read by the Student API; they exist so `migrate:fresh --seed` produces a complete database.

**Files:**
- Create: `database/seeders/CommissionSeeder.php`, `TreasurySeeder.php`, `PayrollSeeder.php`, `ReservationFineSeeder.php`, `MonthlyTeacherQuotaSeeder.php`, `TeacherSessionPriceSeeder.php`, `ComplaintSeeder.php`, `InstituteStatisticsReportSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/Seeders/OperationalDataSeedingTest.php`

**Interfaces:**
- Consumes: seeded `employees`, `branches`, `teachers`, `student_course`, `student_session_reservations` from Task 3.
- Produces: rows in all twelve tables. Nothing downstream depends on them.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Seeders/OperationalDataSeedingTest.php`:

```php
<?php
namespace Tests\Feature\Seeders;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationalDataSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_finance_and_operations_table_is_populated(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        foreach ([
            'commission_rules', 'employee_commission_rule', 'employee_ledgers',
            'main_treasuries', 'main_treasury_logs', 'employee_payrolls', 'teacher_payrolls',
            'reservation_fines', 'monthly_teacher_quotas', 'teacher_session_prices',
            'complaints', 'institute_statistics_reports',
        ] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} was not seeded");
        }
    }

    public function test_payroll_rows_respect_the_unique_period_lock(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        // The migration has unique(['employee_id','month','year']); a duplicate would
        // have thrown during seeding, so reaching here with rows present is the assertion.
        $this->assertGreaterThan(0, DB::table('employee_payrolls')->count());
        $this->assertGreaterThan(0, DB::table('teacher_payrolls')->count());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Seeders/OperationalDataSeedingTest.php`
Expected: FAIL — `commission_rules was not seeded`.

- [ ] **Step 3: Write the commission seeder**

`database/seeders/CommissionSeeder.php` — covers `commission_rules` and `employee_commission_rule`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CommissionSeeder extends Seeder
{
    /** trigger_action is unique(), so these are fixed rather than generated. */
    private const RULES = [
        ['New Student Enrolment', 'student.enrolled',   'percentage', 5.00],
        ['Course Renewal',        'course.renewed',     'percentage', 3.00],
        ['Certificate Issued',    'certificate.issued', 'flat_rate',  5000.00],
        ['International Exam',    'exam.international', 'flat_rate',  10000.00],
    ];

    public function run(): void
    {
        $now = now();

        $rules = [];
        foreach (self::RULES as [$name, $trigger, $type, $value]) {
            $rules[] = [
                'name'             => $name,
                'trigger_action'   => $trigger,
                'calculation_type' => $type,
                'default_value'    => $value,
                'created_at'       => $now,
                'updated_at'       => $now,
            ];
        }
        DB::table('commission_rules')->insert($rules);

        $ruleIds   = DB::table('commission_rules')->pluck('id');
        $employees = DB::table('employees')->pluck('id');

        if ($employees->isEmpty()) {
            $this->command->warn('No employees found. Skipping commission assignments.');

            return;
        }

        $assignments = [];
        foreach ($employees as $employeeId) {
            // unique(['employee_id','commission_rule_id']) — assign each rule at most once.
            foreach ($ruleIds as $ruleId) {
                $assignments[] = [
                    'employee_id'        => $employeeId,
                    'commission_rule_id' => $ruleId,
                    'override_value'     => null,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ];
            }
        }

        foreach (array_chunk($assignments, 500) as $chunk) {
            DB::table('employee_commission_rule')->insert($chunk);
        }
    }
}
```

- [ ] **Step 4: Write the treasury seeder**

`database/seeders/TreasurySeeder.php` — covers `main_treasuries`, `main_treasury_logs` and `employee_ledgers`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TreasurySeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');
        $now      = now();

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping Treasury seeding.');

            return;
        }

        foreach ($branches as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            if (! $employeeId) {
                continue;   // a branch with no staff cannot own a treasury
            }

            $treasuryId = DB::table('main_treasuries')->insertGetId([
                'branch_id'   => $branchId,
                'employee_id' => $employeeId,
                'name'        => 'Main Treasury',
                'balance'     => 5000000,
                'is_active'   => true,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);

            $logs = [];
            for ($i = 1; $i <= 10; $i++) {
                $isIncome = $i % 3 !== 0;
                $logs[]   = [
                    // The migration's enum is lowercase ['income','expense']. App\Enums\
                    // TreasuryLogType is 'Income'/'Expense' and does NOT match — use the
                    // column's own values here.
                    'transaction_type' => $isIncome ? 'income' : 'expense',
                    'branch_id'        => $branchId,
                    'treasury_id'      => $treasuryId,
                    'employee_id'      => $employeeId,
                    'amount'           => $isIncome ? 250000 : 80000,
                    'description'      => $isIncome ? 'Course payment received' : 'Operating expense',
                    'source_type'      => null,
                    'source_id'        => null,
                    'created_at'       => $now->copy()->subDays($i),
                    'updated_at'       => $now,
                ];
            }
            DB::table('main_treasury_logs')->insert($logs);
        }

        $ledgers   = [];
        $employees = DB::table('employees')->pluck('id');
        foreach ($employees as $employeeId) {
            $ledgers[] = [
                'employee_id' => $employeeId,
                'amount'      => 15000,
                'description' => 'Enrolment commission',
                'source_type' => null,
                'source_id'   => null,
                'created_at'  => $now,
                'updated_at'  => $now,
            ];
        }

        foreach (array_chunk($ledgers, 500) as $chunk) {
            DB::table('employee_ledgers')->insert($chunk);
        }
    }
}
```

- [ ] **Step 5: Write the payroll seeder**

`database/seeders/PayrollSeeder.php` — covers `employee_payrolls` and `teacher_payrolls`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PayrollSeeder extends Seeder
{
    public function run(): void
    {
        $now   = now();
        $month = (int) $now->format('n');
        $year  = (int) $now->format('Y');

        $employees = DB::table('employees')->select('id', 'branch_id')->get();
        $rows      = [];

        // unique(['employee_id','month','year']) — one row per employee per period.
        foreach ($employees as $employee) {
            $base       = 500000;
            $commission = 75000;
            $deduction  = 25000;

            $rows[] = [
                'branch_id'         => $employee->branch_id,
                'employee_id'       => $employee->id,
                'month'             => $month,
                'year'              => $year,
                'base_salary'       => $base,
                'total_commissions' => $commission,
                'total_deductions'  => $deduction,
                'net_pay'           => $base + $commission - $deduction,
                // PayrollService hides drafts from admins, so seed something visible.
                'status'            => 'pending_approval',
                'pdf_file_path'     => null,
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('employee_payrolls')->insert($chunk);
        }

        // teachers has no branch_id; teacher_courses does.
        $teacherBranches = DB::table('teacher_courses')
            ->select('teacher_id', 'branch_id')->distinct()->get()
            ->unique('teacher_id');

        $teacherRows = [];
        foreach ($teacherBranches as $teacher) {
            $gross = 400000;

            $teacherRows[] = [
                'branch_id'                => $teacher->branch_id,
                'teacher_id'               => $teacher->teacher_id,
                'month'                    => $month,
                'year'                     => $year,
                'start_date'               => $now->copy()->startOfMonth()->toDateString(),
                'end_date'                 => $now->copy()->endOfMonth()->toDateString(),
                'total_singular_sessions'  => 12,
                'total_plural_sessions'    => 30,
                'gross_salary'             => $gross,
                'previous_month_remainder' => 0,
                'bonus'                    => 20000,
                'advance_amount'           => 0,
                'deductions'               => 15000,
                'net_salary'               => $gross + 20000 - 15000,
                'status'                   => 'pending_approval',
                'pdf_file_path'            => null,
                'created_at'               => $now,
                'updated_at'               => $now,
            ];
        }

        foreach (array_chunk($teacherRows, 500) as $chunk) {
            DB::table('teacher_payrolls')->insert($chunk);
        }
    }
}
```

- [ ] **Step 6: Write the four remaining operational seeders**

`database/seeders/ReservationFineSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReservationFineSeeder extends Seeder
{
    public function run(): void
    {
        // A fine follows a missed session.
        $missed = DB::table('student_session_reservations as r')
            ->join('student_course as sc', 'sc.id', '=', 'r.student_course_id')
            ->where('r.attended', 'absent')
            ->where('r.session_date', '<', now())
            ->select('r.id as reservation_id', 'sc.id as student_course_id', 'sc.branch_id')
            ->limit(150)
            ->get();

        if ($missed->isEmpty()) {
            $this->command->warn('No missed sessions found. Skipping reservation fines.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($missed as $index => $row) {
            $rows[] = [
                'branch_id'         => $row->branch_id,
                'reservation_id'    => $row->reservation_id,
                'student_course_id' => $row->student_course_id,
                'fine_amount'       => 10000,
                'paid'              => $index % 2 === 0,
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('reservation_fines')->insert($chunk);
        }
    }
}
```

`database/seeders/MonthlyTeacherQuotaSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MonthlyTeacherQuotaSeeder extends Seeder
{
    public function run(): void
    {
        // NOTE: monthly_teacher_quotas.teacher_id is constrained to `employees`,
        // not `teachers` — see the migration. Employee ids are what belong here.
        $employees = DB::table('employees')->select('id', 'branch_id')->get();

        if ($employees->isEmpty()) {
            $this->command->warn('No employees found. Skipping monthly teacher quotas.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($employees as $employee) {
            $rows[] = [
                'teacher_id' => $employee->id,
                'branch_id'  => $employee->branch_id,
                'start_date' => $now->copy()->startOfMonth(),
                'hours_sum'  => rand(40, 120),
                'done'       => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('monthly_teacher_quotas')->insert($chunk);
        }
    }
}
```

`database/seeders/TeacherSessionPriceSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TeacherSessionPriceSeeder extends Seeder
{
    public function run(): void
    {
        $teacherBranches = DB::table('teacher_courses')
            ->select('teacher_id', 'branch_id')->distinct()->get()
            ->unique('teacher_id');

        if ($teacherBranches->isEmpty()) {
            $this->command->warn('No teacher_courses found. Skipping session prices.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($teacherBranches as $teacher) {
            $rows[] = [
                'branch_id'             => $teacher->branch_id,
                'teacher_id'            => $teacher->teacher_id,
                'plural_session_price'  => 12000,
                'dual_session_price'    => 20000,
                'created_at'            => $now,
                'updated_at'            => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('teacher_session_prices')->insert($chunk);
        }
    }
}
```

`database/seeders/ComplaintSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ComplaintSeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');
        $userIds  = DB::table('users')->whereNull('deleted_at')->pluck('id');

        if ($branches->isEmpty() || $userIds->count() < 2) {
            $this->command->warn('Not enough users or branches. Skipping complaints.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($branches as $branchId) {
            $employeeId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            foreach ([['low', 'pending'], ['high', 'investigating'], ['medium', 'resolved']] as $i => [$priority, $status]) {
                $parties = $userIds->random(2)->values();

                $rows[] = [
                    'branch_id'        => $branchId,
                    'complainant_id'   => $parties[0],
                    'accused_id'       => $parties[1],
                    'title'            => 'Scheduling conflict report',
                    'description'      => 'A session was double-booked for the same room.',
                    'attachment_file'  => null,
                    'priority'         => $priority,
                    'status'           => $status,
                    'resolution_notes' => $status === 'resolved' ? 'Room reassigned.' : null,
                    'resolved_by'      => $status === 'resolved' ? $employeeId : null,
                    'resolved_at'      => $status === 'resolved' ? $now : null,
                    'created_at'       => $now->copy()->subDays($i + 1),
                    'updated_at'       => $now,
                ];
            }
        }

        DB::table('complaints')->insert($rows);
    }
}
```

`database/seeders/InstituteStatisticsReportSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\ReportType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class InstituteStatisticsReportSeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping statistics reports.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($branches as $branchId) {
            $generatorId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            foreach (ReportType::values() as $type) {
                $rows[] = [
                    'branch_id'    => $branchId,
                    'generator_id' => $generatorId,
                    'pdf'          => null,
                    'type'         => $type,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ];
            }
        }

        DB::table('institute_statistics_reports')->insert($rows);
    }
}
```

- [ ] **Step 7: Wire them into the chain**

`database/seeders/DatabaseSeeder.php` — append after the Task 3 block:

```php
            // 7. Finance & operations (Task 4)
            CommissionSeeder::class,                 // commission_rules + employee_commission_rule
            TreasurySeeder::class,                   // main_treasuries + logs + employee_ledgers
            PayrollSeeder::class,                    // employee_payrolls + teacher_payrolls
            ReservationFineSeeder::class,            // Depends on Sessions
            MonthlyTeacherQuotaSeeder::class,
            TeacherSessionPriceSeeder::class,        // Depends on TeacherCourses
            ComplaintSeeder::class,
            InstituteStatisticsReportSeeder::class,
```

- [ ] **Step 8: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Seeders/OperationalDataSeedingTest.php`
Expected: PASS, 2 tests.

- [ ] **Step 9: Commit**

```bash
./vendor/bin/pint database/seeders
git add database/seeders tests/Feature/Seeders/OperationalDataSeedingTest.php
git commit -m "feat: seed the finance and operations tables"
```

---

### Task 5: Seeders — content and admin

Seven tables, five seeders. This completes the 31.

**Files:**
- Create: `database/seeders/AnnouncementSeeder.php`, `AboutUsSeeder.php`, `AdminStudentNoteSeeder.php`, `StudentBlacklistSeeder.php`, `ManagerAppointmentSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/Seeders/ContentDataSeedingTest.php`

**Interfaces:**
- Consumes: seeded `branches`, `users`, `employees`, `students`.
- Produces: rows in the last seven tables. Nothing downstream depends on them.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Seeders/ContentDataSeedingTest.php`:

```php
<?php
namespace Tests\Feature\Seeders;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContentDataSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_content_and_admin_table_is_populated(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        foreach ([
            'announcements', 'announcments_multimedia', 'about_us_sections',
            'about_us_section_multimedia', 'admin_student_notes',
            'student_blacklists', 'manager_appointments',
        ] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} was not seeded");
        }
    }

    public function test_announcements_include_an_institute_wide_row(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $this->assertGreaterThan(0, DB::table('announcements')->whereNull('branch_id')->count());
    }

    /** No table in the schema is left without rows after a full seed. */
    public function test_no_seeded_table_is_left_empty(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $skip = ['migrations', 'password_reset_tokens', 'failed_jobs', 'personal_access_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches'];

        foreach (DB::connection()->getSchemaBuilder()->getTableListing() as $table) {
            $name = str_contains($table, '.') ? substr(strrchr($table, '.'), 1) : $table;
            if (in_array($name, $skip, true)) {
                continue;
            }
            $this->assertGreaterThan(0, DB::table($name)->count(), "{$name} has no rows after a full seed");
        }
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Seeders/ContentDataSeedingTest.php`
Expected: FAIL — `announcements was not seeded`.

- [ ] **Step 3: Write the five seeders**

`database/seeders/AnnouncementSeeder.php` — covers `announcements` and `announcments_multimedia` (note the table's own misspelling and its `announcment_id` column):

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $adminId = DB::table('users')->whereNull('deleted_at')->value('id');

        if (! $adminId) {
            $this->command->warn('No users found. Skipping announcements.');

            return;
        }

        $now = now();

        // branch_id null = institute-wide. As with holidays, BelongsToBranch's
        // `where branch_id = X` will exclude these rows.
        $targets = collect([null])->merge(DB::table('branches')->pluck('id'));

        foreach ($targets as $branchId) {
            $announcementId = DB::table('announcements')->insertGetId([
                'branch_id'      => $branchId,
                'admin_id'       => $adminId,
                'title'          => $branchId === null ? 'Institute-wide notice' : 'Branch notice',
                'description'    => 'Registration for the new term is now open.',
                'action_payload' => json_encode(['route' => 'courses', 'params' => []]),
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            DB::table('announcments_multimedia')->insert([
                [
                    'announcment_id' => $announcementId,
                    'media_url'      => 'https://placehold.co/800x400.png',
                    'media_type'     => 'image',
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ],
            ]);
        }
    }
}
```

`database/seeders/AboutUsSeeder.php` — covers `about_us_sections` and `about_us_section_multimedia`:

```php
<?php

namespace Database\Seeders;

use App\Enums\AboutUsSection;
use App\Enums\MultimediaType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AboutUsSeeder extends Seeder
{
    private const COPY = [
        'hero'    => ['Learn a language, change your world', 'Linguaphone has taught languages since 1998.'],
        'mission' => ['Our mission', 'To make high-quality language education accessible across Syria.'],
        'vision'  => ['Our vision', 'A generation that communicates confidently in any language.'],
        'goals'   => ['Our goals', 'Small classes, native-speaking instructors, internationally recognised certificates.'],
        'team'    => ['Our team', 'Forty instructors across four branches.'],
    ];

    public function run(): void
    {
        $now = now();

        foreach (AboutUsSection::values() as $section) {
            [$header, $description] = self::COPY[$section];

            $sectionId = DB::table('about_us_sections')->insertGetId([
                'section_name'        => $section,
                'section_header'      => $header,
                'section_description' => $description,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            DB::table('about_us_section_multimedia')->insert([
                [
                    'section_id' => $sectionId,
                    'type'       => MultimediaType::IMAGE->value,
                    'file_url'   => 'https://placehold.co/1200x600.png',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }
}
```

`database/seeders/AdminStudentNoteSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AdminStudentNoteSeeder extends Seeder
{
    public function run(): void
    {
        // admin_id is constrained to `employees`, not `users`.
        $adminId  = DB::table('employees')->value('id');
        $students = DB::table('students')->pluck('id');

        if (! $adminId || $students->isEmpty()) {
            $this->command->warn('No employees or students found. Skipping admin notes.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($students->take(60) as $studentId) {
            $rows[] = [
                'admin_id'    => $adminId,
                'student_id'  => $studentId,
                'description' => 'Student requested a schedule change for the evening group.',
                'created_at'  => $now,
                'updated_at'  => $now,
            ];
        }

        DB::table('admin_student_notes')->insert($rows);
    }
}
```

`database/seeders/StudentBlacklistSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StudentBlacklistSeeder extends Seeder
{
    public function run(): void
    {
        $adminId  = DB::table('employees')->value('id');
        $students = DB::table('students')->pluck('id');

        if (! $adminId || $students->isEmpty()) {
            $this->command->warn('No employees or students found. Skipping blacklists.');

            return;
        }

        $now  = now();
        $rows = [];

        foreach ($students->take(5) as $studentId) {
            $rows[] = [
                'student_id' => $studentId,
                'admin_id'   => $adminId,
                'reason'     => 'Repeated non-payment after three reminders.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('student_blacklists')->insert($rows);
    }
}
```

`database/seeders/ManagerAppointmentSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Enums\ManagerAppointmentStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ManagerAppointmentSeeder extends Seeder
{
    public function run(): void
    {
        $branches = DB::table('branches')->pluck('id');

        if ($branches->isEmpty()) {
            $this->command->warn('No branches found. Skipping manager appointments.');

            return;
        }

        $now      = now();
        $statuses = ManagerAppointmentStatus::values();
        $rows     = [];

        foreach ($branches as $branchId) {
            $secretaryId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            foreach ($statuses as $index => $status) {
                $rows[] = [
                    'secretary_id'     => $secretaryId,
                    'branch_id'        => $branchId,
                    'appointment_date' => $now->copy()->addDays($index + 1)->toDateString(),
                    'appointment_hour' => '11:00:00',
                    'appointer_name'   => 'Walk-in visitor',
                    'description'      => 'Enquiry about the intensive English programme.',
                    'status'           => $status,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ];
            }
        }

        DB::table('manager_appointments')->insert($rows);
    }
}
```

- [ ] **Step 4: Wire them into the chain**

`database/seeders/DatabaseSeeder.php` — append after the Task 4 block:

```php
            // 8. Content & admin (Task 5)
            AnnouncementSeeder::class,        // announcements + announcments_multimedia
            AboutUsSeeder::class,             // about_us_sections + about_us_section_multimedia
            AdminStudentNoteSeeder::class,
            StudentBlacklistSeeder::class,
            ManagerAppointmentSeeder::class,
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Seeders/ContentDataSeedingTest.php`
Expected: PASS, 3 tests. `test_no_seeded_table_is_left_empty` is the one that proves all 31 tables are covered — if it names a table, add it to a seeder rather than to the skip list.

- [ ] **Step 6: Commit**

```bash
./vendor/bin/pint database/seeders
git add database/seeders tests/Feature/Seeders/ContentDataSeedingTest.php
git commit -m "feat: seed the content and admin tables

Completes coverage of all 31 previously unseeded tables."
```

---

### Task 6: Catalog — featured courses, faculty, languages, working hours

Endpoints 1–4. This task establishes the pattern every later service task repeats: interface → base service → cached decorator → logged decorator → resources → controller → routes → binding → tests.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentCatalogServiceInterface.php`
- Create: `app/Services/Student/StudentCatalogService.php`
- Create: `app/Decorators/StudentCatalogService/CachedStudentCatalogService.php`, `LoggedStudentCatalogService.php`
- Create: `app/Http/Resources/Student/FeaturedCourseResource.php`, `FacultyMemberResource.php`, `StudentLanguageResource.php`, `StudentWorkingHoursResource.php`
- Create: `app/Http/Controllers/Api/Student/CatalogController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentCatalogServiceTest.php`, `tests/Unit/Decorators/CachedStudentCatalogServiceTest.php`, `tests/Feature/Student/CatalogEndpointsTest.php`

**Interfaces:**
- Consumes: `ResolvesStudentContext` (Task 2), `User::full_name` and `Course::quizQuestions` (Task 1), `WorkingHoursServiceInterface::getWorkingHours(int $branchId): Collection` (existing).
- Produces:
  - `StudentCatalogServiceInterface::getFeaturedCourses(?int $branchId): Collection`
  - `StudentCatalogServiceInterface::getFacultyMembers(?int $branchId): Collection`
  - `StudentCatalogServiceInterface::getLanguages(): Collection`
  - Cache keys `student_featured_courses_{branchId|all}`, `student_faculty_{branchId|all}`, `student_languages`.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentCatalogServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Services\Student\StudentCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentCatalogServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_featured_courses_are_limited_to_the_given_branch(): void
    {
        $mine  = Branch::factory()->create();
        $other = Branch::factory()->create();

        Course::factory()->create(['branch_id' => $mine->id]);
        Course::factory()->create(['branch_id' => $other->id]);

        $courses = (new StudentCatalogService())->getFeaturedCourses($mine->id);

        $this->assertCount(1, $courses);
        $this->assertSame($mine->id, $courses->first()->branch_id);
    }

    public function test_a_null_branch_returns_courses_from_every_branch(): void
    {
        Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $this->assertCount(2, (new StudentCatalogService())->getFeaturedCourses(null));
    }

    public function test_languages_are_returned_alphabetically(): void
    {
        Language::factory()->create(['name' => 'Spanish']);
        Language::factory()->create(['name' => 'Arabic']);

        $names = (new StudentCatalogService())->getLanguages()->pluck('name')->all();

        $this->assertSame(['Arabic', 'Spanish'], $names);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentCatalogServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentCatalogService` not found.

- [ ] **Step 3: Write the interface**

Create `app/Interfaces/StudentInterfaces/StudentCatalogServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use Illuminate\Database\Eloquent\Collection;

interface StudentCatalogServiceInterface
{
    /** @param int|null $branchId null = institute-wide (a student with no enrolment yet) */
    public function getFeaturedCourses(?int $branchId): Collection;

    public function getFacultyMembers(?int $branchId): Collection;

    public function getLanguages(): Collection;
}
```

- [ ] **Step 4: Write the base service**

Create `app/Services/Student/StudentCatalogService.php`:

```php
<?php

namespace App\Services\Student;

use App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface;
use App\Models\Course;
use App\Models\Language;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Collection;
use Override;

class StudentCatalogService implements StudentCatalogServiceInterface
{
    /** How many courses the home screen shows. */
    private const FEATURED_LIMIT = 10;

    /**
     * withoutGlobalScopes() throughout: BelongsToBranch keys off the authenticated
     * user's employee.branch_id, and a student has no employee row — so the scope
     * would no-op and leak every branch. The branch filter is applied by hand.
     */
    #[Override]
    public function getFeaturedCourses(?int $branchId): Collection
    {
        return Course::withoutGlobalScopes()
            ->with(['language', 'level', 'teachers.employee.user'])
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->orderByDesc('id')
            ->limit(self::FEATURED_LIMIT)
            ->get();
    }

    #[Override]
    public function getFacultyMembers(?int $branchId): Collection
    {
        return Teacher::with(['employee.user', 'courses.language'])
            ->when($branchId, fn ($query) => $query->whereHas(
                'courses',
                fn ($courses) => $courses->where('teacher_courses.branch_id', $branchId)
            ))
            ->get();
    }

    #[Override]
    public function getLanguages(): Collection
    {
        // `languages` has no branch_id — the catalogue is institute-wide by design.
        return Language::orderBy('name')->get();
    }
}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentCatalogServiceTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 6: Write the failing decorator test**

Create `tests/Unit/Decorators/CachedStudentCatalogServiceTest.php`:

```php
<?php
namespace Tests\Unit\Decorators;

use App\Decorators\StudentCatalogService\CachedStudentCatalogService;
use App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedStudentCatalogServiceTest extends TestCase
{
    public function test_featured_courses_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(StudentCatalogServiceInterface::class);
        $inner->shouldReceive('getFeaturedCourses')->once()->andReturn(new Collection());

        $decorator = new CachedStudentCatalogService($inner);
        $decorator->getFeaturedCourses(3);
        $decorator->getFeaturedCourses(3);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }

    public function test_each_branch_gets_its_own_cache_entry(): void
    {
        $inner = Mockery::mock(StudentCatalogServiceInterface::class);
        $inner->shouldReceive('getFeaturedCourses')->twice()->andReturn(new Collection());

        $decorator = new CachedStudentCatalogService($inner);
        $decorator->getFeaturedCourses(3);
        $decorator->getFeaturedCourses(4);   // different branch => different key

        $this->addToAssertionCount(1);
    }

    public function test_a_null_branch_uses_the_institute_wide_key(): void
    {
        $inner = Mockery::mock(StudentCatalogServiceInterface::class);
        $inner->shouldReceive('getFacultyMembers')->once()->andReturn(new Collection());

        (new CachedStudentCatalogService($inner))->getFacultyMembers(null);

        $this->assertTrue(Cache::has('student_faculty_all'));
    }
}
```

- [ ] **Step 7: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Decorators/CachedStudentCatalogServiceTest.php`
Expected: FAIL — `CachedStudentCatalogService` not found.

- [ ] **Step 8: Write the two decorators**

Create `app/Decorators/StudentCatalogService/CachedStudentCatalogService.php`:

```php
<?php

namespace App\Decorators\StudentCatalogService;

use App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentCatalogService implements StudentCatalogServiceInterface
{
    public function __construct(private StudentCatalogServiceInterface $innerService) {}

    public function getFeaturedCourses(?int $branchId): Collection
    {
        // No write methods on this service, so a plain key needs no invalidation.
        return Cache::remember('student_featured_courses_' . $this->scope($branchId), 3600,
            fn () => $this->innerService->getFeaturedCourses($branchId));
    }

    public function getFacultyMembers(?int $branchId): Collection
    {
        return Cache::remember('student_faculty_' . $this->scope($branchId), 3600,
            fn () => $this->innerService->getFacultyMembers($branchId));
    }

    public function getLanguages(): Collection
    {
        return Cache::remember('student_languages', 3600,
            fn () => $this->innerService->getLanguages());
    }

    /** A student with no enrolment has no branch; 'all' keeps that a distinct cache entry. */
    private function scope(?int $branchId): string
    {
        return $branchId === null ? 'all' : (string) $branchId;
    }
}
```

Create `app/Decorators/StudentCatalogService/LoggedStudentCatalogService.php`:

```php
<?php

namespace App\Decorators\StudentCatalogService;

use App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentCatalogService implements StudentCatalogServiceInterface
{
    public function __construct(private StudentCatalogServiceInterface $innerService) {}

    public function getFeaturedCourses(?int $branchId): Collection
    {
        return $this->trace('featured courses', $branchId,
            fn () => $this->innerService->getFeaturedCourses($branchId));
    }

    public function getFacultyMembers(?int $branchId): Collection
    {
        return $this->trace('faculty members', $branchId,
            fn () => $this->innerService->getFacultyMembers($branchId));
    }

    public function getLanguages(): Collection
    {
        return $this->trace('languages', null, fn () => $this->innerService->getLanguages());
    }

    private function trace(string $what, ?int $branchId, callable $call): Collection
    {
        $scope = $branchId === null ? 'all branches' : "Branch ID: {$branchId}";
        $start = microtime(true);
        Log::info("[StudentCatalogService] Fetching {$what} for {$scope}");

        try {
            $result = $call();
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentCatalogService] Fetched {$what} for {$scope} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentCatalogService] FAILED to fetch {$what} for {$scope}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

- [ ] **Step 9: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Decorators/CachedStudentCatalogServiceTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 10: Write the four resources**

Create `app/Http/Resources/Student/FeaturedCourseResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FeaturedCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'badge'       => 'INTENSIVE',                       // TODO: Calculate dynamically later
            'level'       => $this->level->name ?? null,
            'title'       => $this->course_name,
            'description' => $this->description,
            'duration'    => $this->duration . ' Weeks',        // TODO: Calculate dynamically later
            'sessions'    => $this->session_count . ' Sessions',
            'image'       => null,                              // TODO: Calculate dynamically later
            'color'       => '#8B5CF6',                         // TODO: Calculate dynamically later
            'instructors' => $this->whenLoaded('teachers', fn () => $this->teachers->map(fn ($teacher) => [
                'id'    => $teacher->id,
                // `users` has no name column — full_name builds it from first/middle/last.
                'name'  => $teacher->employee?->user?->full_name,
                'role'  => $teacher->employee?->job_title ?? 'Instructor',  // TODO: Calculate dynamically later
                'image' => $teacher->employee?->user?->profile_image,
            ])->values(), []),
        ];
    }
}
```

Create `app/Http/Resources/Student/FacultyMemberResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FacultyMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'name'      => $this->employee?->user?->full_name,
            'role'      => $this->employee?->job_title ?? 'Instructor',
            'bio'       => 'Experienced instructor at Linguaphone.',   // TODO: Calculate dynamically later
            // Derived from the languages of the courses they teach.
            'languages' => $this->whenLoaded('courses',
                fn () => $this->courses->pluck('language.name')->filter()->unique()->values(), []),
            'image'     => $this->employee?->user?->profile_image,
            'bg_color'  => '#FEF3C7',                                  // TODO: Calculate dynamically later
        ];
    }
}
```

Create `app/Http/Resources/Student/StudentLanguageResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentLanguageResource extends JsonResource
{
    /** `languages` has no flag column, so the emoji is mapped from the name. */
    private const FLAGS = [
        'English' => '🇬🇧', 'Spanish' => '🇪🇸', 'German'  => '🇩🇪', 'Japanese' => '🇯🇵',
        'French'  => '🇫🇷', 'Italian' => '🇮🇹', 'Chinese' => '🇨🇳', 'Arabic'   => '🇸🇦',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id'      => $this->id,
            'name'    => $this->name,
            'flag'    => self::FLAGS[$this->name] ?? '🏳️',   // TODO: Calculate dynamically later
            'courses' => (string) $this->courses_number,
        ];
    }
}
```

Create `app/Http/Resources/Student/StudentWorkingHoursResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use App\Enums\DayOfWeek;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentWorkingHoursResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // `day` is cast to DayOfWeek on the model but stays a string from a raw query.
        $dayName = $this->day instanceof DayOfWeek ? $this->day->value : $this->day;

        return [
            'day'   => $dayName,
            'open'  => ! $this->is_closed,
            'hours' => $this->is_closed
                ? 'CLOSED'
                : substr((string) $this->open_hour, 0, 5) . ' - ' . substr((string) $this->close_hour, 0, 5),
        ];
    }
}
```

- [ ] **Step 11: Write the controller**

Create `app/Http/Controllers/Api/Student/CatalogController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\FacultyMemberResource;
use App\Http\Resources\Student\FeaturedCourseResource;
use App\Http\Resources\Student\StudentLanguageResource;
use App\Http\Resources\Student\StudentWorkingHoursResource;
use App\Interfaces\AdminInterfaces\WorkingHoursServiceInterface;
use App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(
        private readonly StudentCatalogServiceInterface $catalogService,
        // Reused rather than duplicated: the Admin service already reads operating_hours
        // and is already decorated and cached under working_hours_{branchId}.
        private readonly WorkingHoursServiceInterface $workingHoursService,
    ) {}

    public function featuredCourses(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        // A student with no enrolment has no branch yet; they still get to browse.
        $branchId = $this->resolveStudentBranchId($student);

        return response()->json([
            'status'  => true,
            'message' => 'Featured courses retrieved successfully.',
            'data'    => FeaturedCourseResource::collection(
                $this->catalogService->getFeaturedCourses($branchId)
            ),
        ], 200);
    }

    public function faculty(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Faculty members retrieved successfully.',
            'data'    => FacultyMemberResource::collection(
                $this->catalogService->getFacultyMembers($this->resolveStudentBranchId($student))
            ),
        ], 200);
    }

    public function languages(Request $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Languages retrieved successfully.',
            'data'    => StudentLanguageResource::collection($this->catalogService->getLanguages()),
        ], 200);
    }

    public function workingHours(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        if (! $branchId = $this->resolveStudentBranchId($student)) {
            return $this->notEnrolledResponse();
        }

        $hours = $this->workingHoursService->getWorkingHours($branchId);
        $open  = $hours->where('is_closed', false);

        return response()->json([
            'status'  => true,
            'message' => 'Institute working hours retrieved successfully.',
            'data'    => [
                // The headline pair the UI shows above the weekly table.
                'working_hours'   => [
                    'start' => substr((string) $open->min('open_hour'), 0, 5),
                    'end'   => substr((string) $open->max('close_hour'), 0, 5),
                ],
                'weekly_schedule' => StudentWorkingHoursResource::collection($hours),
            ],
        ], 200);
    }
}
```

- [ ] **Step 12: Register the binding**

`app/Providers/AppServiceProvider.php` — add the imports and, inside `register()`, after the Finance binding:

```php
use App\Decorators\StudentCatalogService\CachedStudentCatalogService;
use App\Decorators\StudentCatalogService\LoggedStudentCatalogService;
use App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface;
use App\Services\Student\StudentCatalogService;
```

```php
        /**
         * ----------------------------------------------------------
         *  Student role — Logged(Cached(Base)), same pipeline as Admin
         * ----------------------------------------------------------
         */
        $this->app->bind(StudentCatalogServiceInterface::class, function ($app) {
            return new LoggedStudentCatalogService(
                new CachedStudentCatalogService($app->make(StudentCatalogService::class))
            );
        });
```

- [ ] **Step 13: Register the routes**

`routes/api.php` — add the import and, inside the existing `Route::middleware('auth:sanctum')->group(...)` before its closing `});`:

```php
use App\Http\Controllers\Api\Student\CatalogController;
```

```php
    /**
     * ----------------------------------------------------------
     *  Student > Catalog
     * ----------------------------------------------------------
     */
    Route::prefix('v1')->group(function () {
        Route::get('/courses', [CatalogController::class, 'featuredCourses']);
        Route::get('/faculty', [CatalogController::class, 'faculty']);
        Route::get('/languages', [CatalogController::class, 'languages']);
        Route::get('/working-hours', [CatalogController::class, 'workingHours']);
    });
```

Later tasks add their routes inside this same `v1` group.

- [ ] **Step 14: Write the feature test**

Create `tests/Feature/Student/CatalogEndpointsTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Models\OperatingHour;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function enrolledStudent(): array
    {
        $user    = User::factory()->create();
        $student = Student::factory()->create(['user_id' => $user->id]);
        $branch  = Branch::factory()->create();
        $course  = Course::factory()->create(['branch_id' => $branch->id]);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 100,
        ]);

        return [$user, $branch, $course];
    }

    public function test_featured_courses_returns_the_documented_envelope(): void
    {
        [$user] = $this->enrolledStudent();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/courses')
            ->assertOk()
            ->assertJsonStructure([
                'status', 'message',
                'data' => [['id', 'badge', 'level', 'title', 'description',
                            'duration', 'sessions', 'image', 'color', 'instructors']],
            ])
            ->assertJson(['status' => true]);
    }

    public function test_a_user_without_a_student_profile_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/courses')->assertStatus(403)->assertJson(['status' => false]);
    }

    public function test_the_routes_require_a_token(): void
    {
        $this->getJson('/api/v1/courses')->assertStatus(401);
    }

    public function test_languages_include_a_flag_and_a_string_course_count(): void
    {
        [$user] = $this->enrolledStudent();
        Language::factory()->create(['name' => 'English', 'courses_number' => 12]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/languages')
            ->assertOk()
            ->assertJsonFragment(['name' => 'English', 'flag' => '🇬🇧', 'courses' => '12']);
    }

    public function test_working_hours_returns_a_headline_pair_and_a_weekly_schedule(): void
    {
        [$user, $branch] = $this->enrolledStudent();

        OperatingHour::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'day' => 'Sunday',
            'open_hour' => '10:00:00', 'close_hour' => '18:00:00', 'is_closed' => false,
        ]);
        OperatingHour::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'day' => 'Friday',
            'open_hour' => null, 'close_hour' => null, 'is_closed' => true,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/working-hours')
            ->assertOk()
            ->assertJsonPath('data.working_hours.start', '10:00')
            ->assertJsonPath('data.working_hours.end', '18:00')
            ->assertJsonFragment(['day' => 'Friday', 'open' => false, 'hours' => 'CLOSED']);
    }

    public function test_working_hours_refuses_a_student_with_no_enrolment(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/working-hours')->assertStatus(422);
    }
}
```

- [ ] **Step 15: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/CatalogEndpointsTest.php`
Expected: PASS, 6 tests.

- [ ] **Step 16: Commit**

```bash
./vendor/bin/pint app routes
git add app routes/api.php tests/Unit/Services/Student tests/Unit/Decorators/CachedStudentCatalogServiceTest.php tests/Feature/Student
git commit -m "feat(student): catalog endpoints - courses, faculty, languages, working hours"
```

---

### Task 7: Courses — my courses, details, completed, enrol, renew

Endpoints 5–9. The first task with writes, so the first with cache invalidation.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentCourseServiceInterface.php`
- Create: `app/Services/Student/StudentCourseService.php`
- Create: `app/Decorators/StudentCourseService/CachedStudentCourseService.php`, `LoggedStudentCourseService.php`
- Create: `app/Http/Requests/Student/GetCourseDetailsRequest.php`, `BookAppointmentRequest.php`, `RenewCourseRequest.php`
- Create: `app/Http/Resources/Student/EnrolledCourseResource.php`, `CompletedCourseResource.php`, `CourseAttendanceResource.php`, `CourseLibraryFileResource.php`
- Create: `app/Http/Controllers/Api/Student/CourseController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentCourseServiceTest.php`, `tests/Unit/Decorators/CachedStudentCourseServiceTest.php`, `tests/Feature/Student/CourseEndpointsTest.php`

**Interfaces:**
- Consumes: `ResolvesStudentContext`, `StudentCourse` fillable + `reservations()`, `StudentSessionReservation::studentCourse()`, `LibraryFile` + branch trait (Tasks 1–2).
- Produces:
  - `getMyCourses(int $studentId): Collection`
  - `getCompletedCourses(int $studentId): Collection`
  - `getCourseDetails(int $studentId, int $courseId): array` — keys `enrolment`, `attendance`, `documents`, `audio`
  - `enrol(int $studentId, int $courseId): StudentCourse`
  - `requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest`
  - Version counter `student_courses_version_{studentId}`, bumped by `enrol` and `requestRenewal`.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentCourseServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Services\Student\StudentCourseService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentCourseServiceTest extends TestCase
{
    use RefreshDatabase;

    private function enrol(Student $student, bool $ended): StudentCourse
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);

        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
            'start_date' => now()->toDateString(), 'ended' => $ended,
            'paid' => 0, 'total_price' => 1000, 'total_attended_sessions' => $ended ? 28 : 7,
        ]);
    }

    public function test_my_courses_excludes_finished_enrolments(): void
    {
        $student = Student::factory()->create();
        $this->enrol($student, false);
        $this->enrol($student, true);

        $this->assertCount(1, (new StudentCourseService())->getMyCourses($student->id));
    }

    public function test_completed_courses_returns_only_finished_enrolments(): void
    {
        $student = Student::factory()->create();
        $this->enrol($student, false);
        $this->enrol($student, true);

        $this->assertCount(1, (new StudentCourseService())->getCompletedCourses($student->id));
    }

    public function test_one_students_enrolments_are_invisible_to_another(): void
    {
        $mine  = Student::factory()->create();
        $other = Student::factory()->create();
        $this->enrol($other, false);

        $this->assertCount(0, (new StudentCourseService())->getMyCourses($mine->id));
    }

    public function test_enrolling_creates_the_pivot_row_with_the_courses_branch(): void
    {
        $student = Student::factory()->create();
        $branch  = Branch::factory()->create();
        $course  = Course::factory()->create(['branch_id' => $branch->id]);

        $enrolment = (new StudentCourseService())->enrol($student->id, $course->id);

        $this->assertSame($branch->id, $enrolment->branch_id);
        $this->assertFalse((bool) $enrolment->ended);
        $this->assertDatabaseHas('student_course', [
            'student_id' => $student->id, 'course_id' => $course->id,
        ]);
    }

    public function test_enrolling_twice_returns_the_existing_row_rather_than_duplicating(): void
    {
        $student = Student::factory()->create();
        $course  = Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $service = new StudentCourseService();
        $first   = $service->enrol($student->id, $course->id);
        $second  = $service->enrol($student->id, $course->id);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StudentCourse::withoutGlobalScopes()
            ->where('student_id', $student->id)->count());
    }

    public function test_renewal_is_recorded_against_the_enrolment(): void
    {
        $student   = Student::factory()->create();
        $enrolment = $this->enrol($student, false);

        $request = (new StudentCourseService())->requestRenewal($student->id, $enrolment->course_id);

        $this->assertSame($enrolment->id, $request->student_course_id);
        $this->assertSame($enrolment->branch_id, $request->branch_id);
    }

    public function test_details_for_a_course_the_student_is_not_enrolled_in_throws(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $student = Student::factory()->create();
        $course  = Course::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        (new StudentCourseService())->getCourseDetails($student->id, $course->id);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentCourseServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentCourseService` not found.

- [ ] **Step 3: Write the interface**

Create `app/Interfaces/StudentInterfaces/StudentCourseServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;

interface StudentCourseServiceInterface
{
    public function getMyCourses(int $studentId): Collection;

    public function getCompletedCourses(int $studentId): Collection;

    /** @return array{enrolment: StudentCourse, attendance: Collection, documents: \Illuminate\Support\Collection, audio: \Illuminate\Support\Collection} */
    public function getCourseDetails(int $studentId, int $courseId): array;

    public function enrol(int $studentId, int $courseId): StudentCourse;

    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest;
}
```

- [ ] **Step 4: Write the base service**

Create `app/Services/Student/StudentCourseService.php`:

```php
<?php

namespace App\Services\Student;

use App\Enums\LibraryFileType;
use App\Enums\SessionRenewRequestStatus;
use App\Interfaces\StudentInterfaces\StudentCourseServiceInterface;
use App\Models\Course;
use App\Models\CourseSessionRenewRequest;
use App\Models\LibraryFile;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Override;

class StudentCourseService implements StudentCourseServiceInterface
{
    /** No column records how many sessions a renewal buys. */
    private const DEFAULT_RENEWAL_SESSIONS = 10;   // TODO: Calculate dynamically later

    #[Override]
    public function getMyCourses(int $studentId): Collection
    {
        // withoutGlobalScopes(): the student has no employee row, so BelongsToBranch
        // would apply no filter at all — student_id is the real boundary here.
        return StudentCourse::withoutGlobalScopes()
            ->with(['course.level', 'course.teachers.employee.user'])
            ->where('student_id', $studentId)
            ->where('ended', false)
            ->orderByDesc('id')
            ->get();
    }

    #[Override]
    public function getCompletedCourses(int $studentId): Collection
    {
        return StudentCourse::withoutGlobalScopes()
            ->with(['course.language'])
            ->where('student_id', $studentId)
            ->where('ended', true)
            ->orderByDesc('updated_at')
            ->get();
    }

    #[Override]
    public function getCourseDetails(int $studentId, int $courseId): array
    {
        // firstOrFail(): a student may only read a course they are enrolled in.
        $enrolment = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->firstOrFail();

        $attendance = StudentSessionReservation::with('lessonPlan.teacher.employee.user')
            ->where('student_course_id', $enrolment->id)
            ->orderBy('session_date')
            ->get();

        $files = LibraryFile::withoutGlobalScopes()
            ->where('course_id', $courseId)
            ->where('branch_id', $enrolment->branch_id)
            ->get();

        return [
            'enrolment'  => $enrolment,
            'attendance' => $attendance,
            // file_type is cast to LibraryFileType on the model, so compare against the enum.
            'documents'  => $files->where('file_type', LibraryFileType::PDF)->values(),
            'audio'      => $files->where('file_type', LibraryFileType::AUDIO)->values(),
        ];
    }

    #[Override]
    public function enrol(int $studentId, int $courseId): StudentCourse
    {
        return DB::transaction(function () use ($studentId, $courseId) {
            $course = Course::withoutGlobalScopes()->findOrFail($courseId);

            $existing = StudentCourse::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->where('course_id', $courseId)
                ->first();

            // Idempotent: tapping "book" twice is not an error, and there is no unique
            // index on (student_id, course_id) to lean on.
            if ($existing) {
                return $existing;
            }

            return StudentCourse::withoutGlobalScopes()->create([
                'student_id'              => $studentId,
                'course_id'               => $course->id,
                'branch_id'               => $course->branch_id,
                'start_date'              => now()->toDateString(),
                'ended'                   => false,
                'paid'                    => 0,                          // TODO: Calculate dynamically later
                'total_price'             => $course->price_in_new_syp,
                'total_attended_sessions' => 0,
            ]);
        });
    }

    #[Override]
    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest
    {
        $enrolment = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->where('course_id', $courseId)
            ->firstOrFail();

        return CourseSessionRenewRequest::withoutGlobalScopes()->create([
            'student_course_id'      => $enrolment->id,
            'branch_id'              => $enrolment->branch_id,
            'renewal_sessions_count' => self::DEFAULT_RENEWAL_SESSIONS,
            'price'                  => 0,                               // TODO: Calculate dynamically later
            'status'                 => SessionRenewRequestStatus::ACCEPTED->value,
        ]);
    }
}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentCourseServiceTest.php`
Expected: PASS, 7 tests.

- [ ] **Step 6: Write the failing decorator test**

Create `tests/Unit/Decorators/CachedStudentCourseServiceTest.php`:

```php
<?php
namespace Tests\Unit\Decorators;

use App\Decorators\StudentCourseService\CachedStudentCourseService;
use App\Interfaces\StudentInterfaces\StudentCourseServiceInterface;
use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedStudentCourseServiceTest extends TestCase
{
    public function test_my_courses_is_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('getMyCourses')->once()->andReturn(new Collection());

        $decorator = new CachedStudentCourseService($inner);
        $decorator->getMyCourses(7);
        $decorator->getMyCourses(7);

        $this->addToAssertionCount(1);
    }

    public function test_enrolling_orphans_the_students_cached_lists(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('getMyCourses')->twice()->andReturn(new Collection());
        $inner->shouldReceive('enrol')->once()->andReturn(new StudentCourse());

        $decorator = new CachedStudentCourseService($inner);
        $decorator->getMyCourses(7);
        $decorator->enrol(7, 100);
        $decorator->getMyCourses(7);   // version bumped => cache miss => inner hit again

        $this->addToAssertionCount(1);
    }

    /** increment() on a missing key lands on 1, which equals the read default. */
    public function test_the_very_first_write_still_invalidates(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('requestRenewal')->once()->andReturn(new CourseSessionRenewRequest());

        (new CachedStudentCourseService($inner))->requestRenewal(7, 100);

        $this->assertGreaterThan(1, (int) Cache::get('student_courses_version_7'));
    }

    public function test_one_students_cache_is_not_shared_with_another(): void
    {
        $inner = Mockery::mock(StudentCourseServiceInterface::class);
        $inner->shouldReceive('getMyCourses')->twice()->andReturn(new Collection());

        $decorator = new CachedStudentCourseService($inner);
        $decorator->getMyCourses(7);
        $decorator->getMyCourses(8);

        $this->addToAssertionCount(1);
    }
}
```

- [ ] **Step 7: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Decorators/CachedStudentCourseServiceTest.php`
Expected: FAIL — `CachedStudentCourseService` not found.

- [ ] **Step 8: Write the two decorators**

Create `app/Decorators/StudentCourseService/CachedStudentCourseService.php`:

```php
<?php

namespace App\Decorators\StudentCourseService;

use App\Interfaces\StudentInterfaces\StudentCourseServiceInterface;
use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentCourseService implements StudentCourseServiceInterface
{
    public function __construct(private StudentCourseServiceInterface $innerService) {}

    public function getMyCourses(int $studentId): Collection
    {
        $version = $this->version($studentId);

        return Cache::remember("student_my_courses_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->getMyCourses($studentId));
    }

    public function getCompletedCourses(int $studentId): Collection
    {
        $version = $this->version($studentId);

        return Cache::remember("student_completed_courses_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->getCompletedCourses($studentId));
    }

    public function getCourseDetails(int $studentId, int $courseId): array
    {
        $version = $this->version($studentId);

        return Cache::remember("student_course_details_v{$version}_{$studentId}_{$courseId}", 3600,
            fn () => $this->innerService->getCourseDetails($studentId, $courseId));
    }

    public function enrol(int $studentId, int $courseId): StudentCourse
    {
        $result = $this->innerService->enrol($studentId, $courseId);
        $this->bumpVersion($studentId);

        return $result;
    }

    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest
    {
        $result = $this->innerService->requestRenewal($studentId, $courseId);
        $this->bumpVersion($studentId);

        return $result;
    }

    private function versionKey(int $studentId): string
    {
        return "student_courses_version_{$studentId}";
    }

    private function version(int $studentId): int
    {
        return (int) Cache::get($this->versionKey($studentId), 1);
    }

    /**
     * Version-key strategy: bumping one number orphans every cached list for this
     * student at once. add() first because increment() on a missing key lands on 1 —
     * the same value the read default uses — so the first write would otherwise leave
     * every cached entry live.
     */
    private function bumpVersion(int $studentId): void
    {
        Cache::add($this->versionKey($studentId), 1, 3600);
        Cache::increment($this->versionKey($studentId));
    }
}
```

Create `app/Decorators/StudentCourseService/LoggedStudentCourseService.php`:

```php
<?php

namespace App\Decorators\StudentCourseService;

use App\Interfaces\StudentInterfaces\StudentCourseServiceInterface;
use App\Models\CourseSessionRenewRequest;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentCourseService implements StudentCourseServiceInterface
{
    public function __construct(private StudentCourseServiceInterface $innerService) {}

    public function getMyCourses(int $studentId): Collection
    {
        return $this->trace("Fetching active courses for Student ID: {$studentId}",
            fn () => $this->innerService->getMyCourses($studentId));
    }

    public function getCompletedCourses(int $studentId): Collection
    {
        return $this->trace("Fetching completed courses for Student ID: {$studentId}",
            fn () => $this->innerService->getCompletedCourses($studentId));
    }

    public function getCourseDetails(int $studentId, int $courseId): array
    {
        return $this->trace("Fetching Course ID: {$courseId} details for Student ID: {$studentId}",
            fn () => $this->innerService->getCourseDetails($studentId, $courseId));
    }

    public function enrol(int $studentId, int $courseId): StudentCourse
    {
        return $this->trace("Enrolling Student ID: {$studentId} in Course ID: {$courseId}",
            fn () => $this->innerService->enrol($studentId, $courseId));
    }

    public function requestRenewal(int $studentId, int $courseId): CourseSessionRenewRequest
    {
        return $this->trace("Renewing Course ID: {$courseId} for Student ID: {$studentId}",
            fn () => $this->innerService->requestRenewal($studentId, $courseId));
    }

    private function trace(string $message, callable $call): mixed
    {
        $start = microtime(true);
        Log::info("[StudentCourseService] {$message}");

        try {
            $result = $call();
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentCourseService] Done: {$message} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentCourseService] FAILED: {$message}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

- [ ] **Step 9: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Decorators/CachedStudentCourseServiceTest.php`
Expected: PASS, 4 tests.

- [ ] **Step 10: Write the three requests**

Create `app/Http/Requests/Student/GetCourseDetailsRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class GetCourseDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The CDC sends `course_ id` (with a space); we accept the clean key.
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
```

Create `app/Http/Requests/Student/BookAppointmentRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class BookAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
```

Create `app/Http/Requests/Student/RenewCourseRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class RenewCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
```

- [ ] **Step 11: Write the four resources**

Create `app/Http/Resources/Student/EnrolledCourseResource.php` — wraps a `StudentCourse` pivot row:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EnrolledCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $course   = $this->course;
        $sessions = (int) ($course->session_count ?? 0);

        return [
            'id'          => $course?->id,
            'title'       => $course?->course_name,
            'level'       => $course?->level?->name,
            'level_color' => '#8B5CF6',                    // TODO: Calculate dynamically later
            'schedule'    => 'Tue & Thu, 4:00 PM - 6:00 PM', // TODO: Calculate dynamically later
            'instructor'  => $course?->teachers->first()?->employee?->user?->full_name,
            // Real: attended sessions over the course's total. Guarded against a
            // course with session_count 0, which would divide by zero.
            'progress'    => $sessions > 0
                ? round(((int) $this->total_attended_sessions) / $sessions, 2)
                : 0,
            'image'       => null,                          // TODO: Calculate dynamically later
        ];
    }
}
```

Create `app/Http/Resources/Student/CompletedCourseResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompletedCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->course?->id,
            'title'          => $this->course?->course_name,
            'completed_date' => $this->updated_at?->format('M j, Y'),
            'grade'          => 85,                          // TODO: Calculate dynamically later
            'language'       => $this->course?->language?->name,
        ];
    }
}
```

Create `app/Http/Resources/Student/CourseAttendanceResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseAttendanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'     => $this->id,
            'date'   => $this->session_date?->toDateString(),
            'topic'  => $this->lessonPlan?->teacher?->employee?->user?->full_name,
            'status' => $this->attended,
        ];
    }
}
```

Create `app/Http/Resources/Student/CourseLibraryFileResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use App\Enums\LibraryFileType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseLibraryFileResource extends JsonResource
{
    /** No icon or colour column exists; both are derived from file_type. */
    private const PRESENTATION = [
        'PDF'   => ['picture_as_pdf', '#EF4444'],
        'Audio' => ['audio_file', '#3B82F6'],
        'Video' => ['video_file', '#10B981'],
    ];

    public function toArray(Request $request): array
    {
        $type = $this->file_type instanceof LibraryFileType ? $this->file_type->value : $this->file_type;
        [$icon, $color] = self::PRESENTATION[$type] ?? ['insert_drive_file', '#6B7280'];

        return [
            'id'          => $this->id,
            'name'        => $this->file_name,
            'description' => 'Course material',                // TODO: Calculate dynamically later
            'size'        => round(((int) $this->size_bytes) / 1048576, 1) . 'MB',
            'type'        => strtolower($type),
            // Rows store a public URL, not a relative path (see FileStorageService).
            'url'         => $this->path,
            'icon'        => $icon,                            // TODO: Calculate dynamically later
            'color'       => $color,                           // TODO: Calculate dynamically later
        ];
    }
}
```

- [ ] **Step 12: Write the controller**

Create `app/Http/Controllers/Api/Student/CourseController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\BookAppointmentRequest;
use App\Http\Requests\Student\GetCourseDetailsRequest;
use App\Http\Requests\Student\RenewCourseRequest;
use App\Http\Resources\Student\CompletedCourseResource;
use App\Http\Resources\Student\CourseAttendanceResource;
use App\Http\Resources\Student\CourseLibraryFileResource;
use App\Http\Resources\Student\EnrolledCourseResource;
use App\Interfaces\StudentInterfaces\StudentCourseServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentCourseServiceInterface $courseService) {}

    public function myCourses(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'My enrolled courses retrieved successfully.',
            'data'    => EnrolledCourseResource::collection($this->courseService->getMyCourses($student->id)),
        ], 200);
    }

    public function completed(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Completed courses retrieved successfully.',
            'data'    => [
                'courses' => CompletedCourseResource::collection(
                    $this->courseService->getCompletedCourses($student->id)
                ),
            ],
        ], 200);
    }

    public function details(GetCourseDetailsRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        try {
            $details = $this->courseService->getCourseDetails(
                $student->id, (int) $request->validated()['course_id']
            );
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => false,
                'message' => 'You are not enrolled in this course.',
            ], 404);
        }

        return response()->json([
            'status'    => true,
            'message'   => 'Course details retrieved successfully.',
            'follow_up' => true,                                   // TODO: Calculate dynamically later
            'data'      => [
                'attendance' => CourseAttendanceResource::collection($details['attendance']),
                'library'    => [
                    'documents'        => CourseLibraryFileResource::collection($details['documents']),
                    'audio_recordings' => CourseLibraryFileResource::collection($details['audio']),
                ],
            ],
        ], 200);
    }

    public function bookAppointment(BookAppointmentRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $this->courseService->enrol($student->id, (int) $request->validated()['course_id']);

        return response()->json([
            'status'  => true,
            'message' => 'Enrolled in course successfully.',
        ], 201);
    }

    public function renew(RenewCourseRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        try {
            $this->courseService->requestRenewal($student->id, (int) $request->validated()['course_id']);
        } catch (ModelNotFoundException) {
            return $this->notEnrolledResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Course subscription renewed successfully.',
        ], 201);
    }
}
```

- [ ] **Step 13: Register the binding and the routes**

`app/Providers/AppServiceProvider.php` — imports plus, next to the Catalog binding:

```php
use App\Decorators\StudentCourseService\CachedStudentCourseService;
use App\Decorators\StudentCourseService\LoggedStudentCourseService;
use App\Interfaces\StudentInterfaces\StudentCourseServiceInterface;
use App\Services\Student\StudentCourseService;
```

```php
        $this->app->bind(StudentCourseServiceInterface::class, function ($app) {
            return new LoggedStudentCourseService(
                new CachedStudentCourseService($app->make(StudentCourseService::class))
            );
        });
```

`routes/api.php` — add `use App\Http\Controllers\Api\Student\CourseController;` and, inside the existing `Route::prefix('v1')` group from Task 6:

```php
        Route::get('/courses/my-courses', [CourseController::class, 'myCourses']);
        Route::get('/courses-completed', [CourseController::class, 'completed']);
        Route::get('/my-course-details', [CourseController::class, 'details']);
        Route::post('/book-appointment', [CourseController::class, 'bookAppointment']);
        Route::post('/renew-course', [CourseController::class, 'renew']);
```

`/courses/my-courses` must be declared **after** `/courses` from Task 6 but they do not collide — `/courses` is registered without a trailing segment, so Laravel matches them distinctly.

- [ ] **Step 14: Write the feature test**

Create `tests/Feature/Student/CourseEndpointsTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Enums\LibraryFileType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Language;
use App\Models\LessonPlan;
use App\Models\Level;
use App\Models\LibraryFile;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CourseEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Student $student;
    private Branch $branch;
    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user    = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);
        $this->branch  = Branch::factory()->create();
        $this->course  = Course::factory()->create([
            'branch_id' => $this->branch->id, 'session_count' => 28,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function enrol(bool $ended = false, int $attended = 7): StudentCourse
    {
        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id'  => $this->branch->id, 'start_date' => now()->toDateString(),
            'ended' => $ended, 'paid' => 0, 'total_price' => 1000,
            'total_attended_sessions' => $attended,
        ]);
    }

    public function test_my_courses_reports_progress_as_attended_over_total(): void
    {
        $this->enrol(false, 21);   // 21 of 28

        $this->getJson('/api/v1/courses/my-courses')
            ->assertOk()
            ->assertJsonPath('data.0.progress', 0.75)
            ->assertJsonStructure(['data' => [['id', 'title', 'level', 'level_color',
                                               'schedule', 'instructor', 'progress', 'image']]]);
    }

    public function test_my_courses_omits_finished_enrolments(): void
    {
        $this->enrol(true, 28);

        $this->getJson('/api/v1/courses/my-courses')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_completed_courses_nests_the_list_under_courses(): void
    {
        $this->enrol(true, 28);

        $this->getJson('/api/v1/courses-completed')
            ->assertOk()
            ->assertJsonCount(1, 'data.courses')
            ->assertJsonStructure(['data' => ['courses' => [['id', 'title', 'completed_date',
                                                             'grade', 'language']]]]);
    }

    public function test_course_details_splits_the_library_by_file_type(): void
    {
        $enrolment  = $this->enrol();
        $lessonPlan = LessonPlan::factory()->create();

        StudentSessionReservation::create([
            'lesson_plan_id' => $lessonPlan->id, 'student_course_id' => $enrolment->id,
            'session_date' => now()->subDay(), 'dual_session' => false, 'is_fixed' => true,
            'session_type' => 'virtual', 'attended' => 'attended', 'session_content' => 'Grammar',
        ]);

        foreach ([LibraryFileType::PDF, LibraryFileType::AUDIO] as $type) {
            LibraryFile::withoutGlobalScopes()->create([
                'branch_id' => $this->branch->id, 'course_id' => $this->course->id,
                'language_id' => Language::factory()->create()->id,
                'level_id' => Level::factory()->create()->id,
                'directory_id' => \App\Models\libraryDirectory::withoutGlobalScopes()->create([
                    'branch_id' => $this->branch->id, 'name' => 'Root',
                ])->id,
                'file_name' => 'Material.' . $type->value, 'file_type' => $type->value,
                'size_bytes' => 2621440, 'path' => 'https://example.test/file',
            ]);
        }

        $this->getJson('/api/v1/my-course-details?course_id=' . $this->course->id)
            ->assertOk()
            ->assertJsonPath('follow_up', true)
            ->assertJsonCount(1, 'data.attendance')
            ->assertJsonCount(1, 'data.library.documents')
            ->assertJsonCount(1, 'data.library.audio_recordings');
    }

    public function test_course_details_is_refused_for_a_course_the_student_is_not_in(): void
    {
        $this->getJson('/api/v1/my-course-details?course_id=' . $this->course->id)
            ->assertStatus(404);
    }

    public function test_course_details_validates_its_query_parameter(): void
    {
        $this->getJson('/api/v1/my-course-details')->assertStatus(422);
    }

    public function test_booking_an_appointment_enrols_the_student(): void
    {
        $this->postJson('/api/v1/book-appointment', ['course_id' => $this->course->id])
            ->assertStatus(201)
            ->assertJson(['status' => true, 'message' => 'Enrolled in course successfully.']);

        $this->assertDatabaseHas('student_course', [
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
        ]);
    }

    public function test_renewing_records_a_request_against_the_enrolment(): void
    {
        $enrolment = $this->enrol();

        $this->postJson('/api/v1/renew-course?course_id=' . $this->course->id)
            ->assertStatus(201);

        $this->assertDatabaseHas('course_session_renew_requests', [
            'student_course_id' => $enrolment->id, 'branch_id' => $this->branch->id,
        ]);
    }

    public function test_renewing_without_an_enrolment_is_refused(): void
    {
        $this->postJson('/api/v1/renew-course?course_id=' . $this->course->id)
            ->assertStatus(422);
    }
}
```

If `LessonPlan::factory()` does not exist yet, create `database/factories/LessonPlanFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\LessonPlan;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Factories\Factory;

class LessonPlanFactory extends Factory
{
    protected $model = LessonPlan::class;

    public function definition(): array
    {
        return [
            'teacher_id' => Teacher::inRandomOrder()->first()?->id ?? Teacher::factory(),
            'plan_date'  => now()->toDateString(),
        ];
    }
}
```

and `database/factories/TeacherFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Factories\Factory;

class TeacherFactory extends Factory
{
    protected $model = Teacher::class;

    public function definition(): array
    {
        // `teachers` has no branch_id — the branch lives on the employee.
        return [
            'employee_id' => Employee::withoutGlobalScopes()->inRandomOrder()->first()?->id
                ?? Employee::factory(),
        ];
    }
}
```

and `database/factories/EmployeeFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return [
            'user_id'   => User::factory(),
            'branch_id' => Branch::inRandomOrder()->first()?->id ?? Branch::factory(),
            'job_title' => 'Instructor',
        ];
    }
}
```

Add `use HasFactory;` to `app/Models/LessonPlan.php`, `app/Models/Teacher.php` and `app/Models/Employee.php` if any is missing it.

- [ ] **Step 15: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/CourseEndpointsTest.php`
Expected: PASS, 9 tests.

- [ ] **Step 16: Commit**

```bash
./vendor/bin/pint app routes database/factories
git add app routes/api.php database/factories tests
git commit -m "feat(student): course endpoints - my courses, details, completed, enrol, renew"
```

---

### Task 8: Exams — questions, submit, international request

Endpoints 10–12. Two of the three have nowhere to write.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentExamServiceInterface.php`
- Create: `app/Services/Student/StudentExamService.php`
- Create: `app/Decorators/StudentExamService/CachedStudentExamService.php`, `LoggedStudentExamService.php`
- Create: `app/Http/Requests/Student/GetExamQuestionsRequest.php`, `SubmitExamAnswersRequest.php`, `InternationalExamRequestRequest.php`
- Create: `app/Http/Resources/Student/ExamQuestionResource.php`
- Create: `app/Http/Controllers/Api/Student/ExamController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentExamServiceTest.php`, `tests/Feature/Student/ExamEndpointsTest.php`

**Interfaces:**
- Consumes: `Course::quizQuestions()`, `QuizQuestion::answers()` (Task 1); `ResolvesStudentContext` (Task 2).
- Produces:
  - `getExamQuestions(int $courseId, ?int $branchId): Collection`
  - `recordSubmission(int $studentId, array $payload): void`
  - `requestInternationalExam(int $studentId, int $courseId, int $branchId): StudentInternationalExamRequest`
  - Cache key `student_exam_questions_{courseId}_{branchId|all}`.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentExamServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionAnswer;
use App\Models\Student;
use App\Services\Student\StudentExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StudentExamServiceTest extends TestCase
{
    use RefreshDatabase;

    private function question(Course $course, string $correct): QuizQuestion
    {
        $question = QuizQuestion::withoutGlobalScopes()->create([
            'course_id' => $course->id, 'branch_id' => $course->branch_id,
            'question'  => 'Pick the right one.',
        ]);

        foreach (['had have', 'had had', 'would have had', 'had'] as $answer) {
            QuizQuestionAnswer::create([
                'quiz_question_id'  => $question->id,
                'answer'            => $answer,
                'is_correct_answer' => $answer === $correct,
            ]);
        }

        return $question;
    }

    public function test_questions_are_scoped_to_the_requested_course(): void
    {
        $branch = Branch::factory()->create();
        $mine   = Course::factory()->create(['branch_id' => $branch->id]);
        $other  = Course::factory()->create(['branch_id' => $branch->id]);

        $this->question($mine, 'had had');
        $this->question($other, 'had had');

        $questions = (new StudentExamService())->getExamQuestions($mine->id, $branch->id);

        $this->assertCount(1, $questions);
        $this->assertSame($mine->id, $questions->first()->course_id);
    }

    public function test_answers_are_eager_loaded_so_the_resource_can_letter_them(): void
    {
        $branch = Branch::factory()->create();
        $course = Course::factory()->create(['branch_id' => $branch->id]);
        $this->question($course, 'had had');

        $question = (new StudentExamService())->getExamQuestions($course->id, $branch->id)->first();

        $this->assertTrue($question->relationLoaded('answers'));
        $this->assertCount(4, $question->answers);
    }

    /** No attempts table exists, so a submission is logged and discarded. */
    public function test_a_submission_is_logged_rather_than_persisted(): void
    {
        Log::shouldReceive('info')->once()->withArgs(
            fn (string $message) => str_contains($message, 'Exam submission')
        );

        (new StudentExamService())->recordSubmission(Student::factory()->create()->id, [
            'exam_id' => 1,
            'answers' => [['question_id' => 1, 'selected_option' => 'B']],
            'time_taken_seconds' => 1200,
        ]);

        $this->addToAssertionCount(1);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentExamServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentExamService` not found.

- [ ] **Step 3: Write the interface and base service**

Create `app/Interfaces/StudentInterfaces/StudentExamServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;

interface StudentExamServiceInterface
{
    public function getExamQuestions(int $courseId, ?int $branchId): Collection;

    /** No attempts table exists — the payload is logged, not stored. */
    public function recordSubmission(int $studentId, array $payload): void;

    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest;
}
```

Create `app/Services/Student/StudentExamService.php`:

```php
<?php

namespace App\Services\Student;

use App\Enums\InternationalExamRequestStatus;
use App\Interfaces\StudentInterfaces\StudentExamServiceInterface;
use App\Models\QuizQuestion;
use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Override;

class StudentExamService implements StudentExamServiceInterface
{
    /** No column records what an international exam costs. */
    private const INTERNATIONAL_EXAM_PRICE = 500000;   // TODO: Calculate dynamically later

    #[Override]
    public function getExamQuestions(int $courseId, ?int $branchId): Collection
    {
        return QuizQuestion::withoutGlobalScopes()
            ->with('answers')
            ->where('course_id', $courseId)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->orderBy('id')
            ->get();
    }

    #[Override]
    public function recordSubmission(int $studentId, array $payload): void
    {
        // TODO: Calculate dynamically later — there is no attempts/answers table to
        // write to, so scoring is impossible. The payload is logged so nothing is lost
        // until a migration is allowed.
        Log::info('[StudentExamService] Exam submission received', [
            'student_id'         => $studentId,
            'exam_id'            => $payload['exam_id'] ?? null,
            'answers'            => $payload['answers'] ?? [],
            'time_taken_seconds' => $payload['time_taken_seconds'] ?? null,
        ]);
    }

    #[Override]
    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest {
        // This table keeps student_id AND course_id: course_id is the course itself,
        // not an enrolment, so the student is not derivable from it.
        return StudentInternationalExamRequest::withoutGlobalScopes()->create([
            'student_id' => $studentId,
            'course_id'  => $courseId,
            'branch_id'  => $branchId,
            'price'      => self::INTERNATIONAL_EXAM_PRICE,
            'status'     => InternationalExamRequestStatus::PENDING->value,
            'notes'      => 'Requested through the student application.',
        ]);
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentExamServiceTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 5: Write the two decorators**

Create `app/Decorators/StudentExamService/CachedStudentExamService.php`:

```php
<?php

namespace App\Decorators\StudentExamService;

use App\Interfaces\StudentInterfaces\StudentExamServiceInterface;
use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentExamService implements StudentExamServiceInterface
{
    public function __construct(private StudentExamServiceInterface $innerService) {}

    public function getExamQuestions(int $courseId, ?int $branchId): Collection
    {
        // The question bank is written by admins, not students, so nothing on this
        // service invalidates it — a plain key is enough.
        $scope = $branchId === null ? 'all' : (string) $branchId;

        return Cache::remember("student_exam_questions_{$courseId}_{$scope}", 3600,
            fn () => $this->innerService->getExamQuestions($courseId, $branchId));
    }

    public function recordSubmission(int $studentId, array $payload): void
    {
        // Nothing is stored, so nothing is cached and nothing needs dropping.
        $this->innerService->recordSubmission($studentId, $payload);
    }

    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest {
        // No read method on this service exposes these requests, so there is no key to bump.
        return $this->innerService->requestInternationalExam($studentId, $courseId, $branchId);
    }
}
```

Create `app/Decorators/StudentExamService/LoggedStudentExamService.php`:

```php
<?php

namespace App\Decorators\StudentExamService;

use App\Interfaces\StudentInterfaces\StudentExamServiceInterface;
use App\Models\StudentInternationalExamRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentExamService implements StudentExamServiceInterface
{
    public function __construct(private StudentExamServiceInterface $innerService) {}

    public function getExamQuestions(int $courseId, ?int $branchId): Collection
    {
        $start = microtime(true);
        Log::info("[StudentExamService] Fetching questions for Course ID: {$courseId}");

        try {
            $result = $this->innerService->getExamQuestions($courseId, $branchId);
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentExamService] Fetched questions for Course ID: {$courseId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentExamService] FAILED to fetch questions for Course ID: {$courseId}. Error: " . $e->getMessage());
            throw $e;
        }
    }

    public function recordSubmission(int $studentId, array $payload): void
    {
        Log::info("[StudentExamService] Recording submission for Student ID: {$studentId}");

        try {
            $this->innerService->recordSubmission($studentId, $payload);
        } catch (\Exception $e) {
            Log::error("[StudentExamService] FAILED to record submission for Student ID: {$studentId}. Error: " . $e->getMessage());
            throw $e;
        }
    }

    public function requestInternationalExam(
        int $studentId, int $courseId, int $branchId
    ): StudentInternationalExamRequest {
        $start = microtime(true);
        Log::info("[StudentExamService] International exam request from Student ID: {$studentId}");

        try {
            $result = $this->innerService->requestInternationalExam($studentId, $courseId, $branchId);
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentExamService] Recorded international exam request in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentExamService] FAILED international exam request for Student ID: {$studentId}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

- [ ] **Step 6: Write the three requests**

Create `app/Http/Requests/Student/GetExamQuestionsRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class GetExamQuestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The CDC sends `id_course` as form data on a GET; we take a clean query param.
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
```

Create `app/Http/Requests/Student/SubmitExamAnswersRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class SubmitExamAnswersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // snake_case, unlike the CDC's questionId / selectedOption.
        return [
            'exam_id'                    => 'required|integer',
            'answers'                    => 'required|array|min:1',
            'answers.*.question_id'      => 'required|integer|exists:quiz_questions,id',
            'answers.*.selected_option'  => 'required|string|max:5',
            'time_taken_seconds'         => 'required|integer|min:0',
        ];
    }
}
```

Create `app/Http/Requests/Student/InternationalExamRequestRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class InternationalExamRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
```

- [ ] **Step 7: Write the resource**

Create `app/Http/Resources/Student/ExamQuestionResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamQuestionResource extends JsonResource
{
    /** quiz_question_answers has ids, not letters; the client works in A/B/C/D. */
    private const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F'];

    public function toArray(Request $request): array
    {
        $answers = $this->answers->values();

        $options = $answers->map(fn ($answer, $index) => [
            'id'   => self::LETTERS[$index] ?? (string) ($index + 1),
            'text' => $answer->answer,
        ])->all();

        $correctIndex = $answers->search(fn ($answer) => (bool) $answer->is_correct_answer);

        return [
            'id'             => $this->id,
            'category'       => 'General',                 // TODO: Calculate dynamically later
            'question'       => $this->question,
            'quote'          => null,                      // TODO: Calculate dynamically later
            'options'        => $options,
            // Sent with the questions, as the contract documents, so the client can
            // reveal the answer the moment the student commits.
            'correct_answer' => $correctIndex === false ? null : (self::LETTERS[$correctIndex] ?? null),
        ];
    }
}
```

- [ ] **Step 8: Write the controller**

Create `app/Http/Controllers/Api/Student/ExamController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\GetExamQuestionsRequest;
use App\Http\Requests\Student\InternationalExamRequestRequest;
use App\Http\Requests\Student\SubmitExamAnswersRequest;
use App\Http\Resources\Student\ExamQuestionResource;
use App\Interfaces\StudentInterfaces\StudentExamServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;

class ExamController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentExamServiceInterface $examService) {}

    public function questions(GetExamQuestionsRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $courseId  = (int) $request->validated()['course_id'];
        $questions = $this->examService->getExamQuestions(
            $courseId, $this->resolveStudentBranchId($student)
        );

        return response()->json([
            'status'  => true,
            'message' => 'Exam questions retrieved successfully.',
            'data'    => [
                // No `exams` table: quiz questions hang off a course, so the course is the exam.
                'exam_id'         => $courseId,               // TODO: Calculate dynamically later
                'exam_title'      => 'Course Assessment',     // TODO: Calculate dynamically later
                'total_questions' => $questions->count(),
                'questions'       => ExamQuestionResource::collection($questions),
            ],
        ], 200);
    }

    public function submit(SubmitExamAnswersRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $this->examService->recordSubmission($student->id, $request->validated());

        return response()->json([
            'status'  => true,
            'message' => 'Exam submitted successfully.',
        ], 200);
    }

    public function internationalRequest(InternationalExamRequestRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        if (! $branchId = $this->resolveStudentBranchId($student)) {
            return $this->notEnrolledResponse();
        }

        $this->examService->requestInternationalExam(
            $student->id, (int) $request->validated()['course_id'], $branchId
        );

        return response()->json([
            'status'  => true,
            'message' => 'International exam request submitted successfully.',
        ], 201);
    }
}
```

- [ ] **Step 9: Register the binding and the routes**

`app/Providers/AppServiceProvider.php`:

```php
use App\Decorators\StudentExamService\CachedStudentExamService;
use App\Decorators\StudentExamService\LoggedStudentExamService;
use App\Interfaces\StudentInterfaces\StudentExamServiceInterface;
use App\Services\Student\StudentExamService;
```

```php
        $this->app->bind(StudentExamServiceInterface::class, function ($app) {
            return new LoggedStudentExamService(
                new CachedStudentExamService($app->make(StudentExamService::class))
            );
        });
```

`routes/api.php` — add `use App\Http\Controllers\Api\Student\ExamController;` and, inside the `v1` group:

```php
        Route::get('/exams/questions', [ExamController::class, 'questions']);
        Route::post('/exams/submit', [ExamController::class, 'submit']);
        Route::post('/international-exam-request', [ExamController::class, 'internationalRequest']);
```

- [ ] **Step 10: Write the feature test**

Create `tests/Feature/Student/ExamEndpointsTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionAnswer;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExamEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Student $student;
    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user    = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);
        $branch        = Branch::factory()->create();
        $this->course  = Course::factory()->create(['branch_id' => $branch->id]);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id' => $branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function seedQuestion(string $correct = 'had had'): QuizQuestion
    {
        $question = QuizQuestion::withoutGlobalScopes()->create([
            'course_id' => $this->course->id, 'branch_id' => $this->course->branch_id,
            'question'  => 'Identify the correct conditional structure.',
        ]);

        foreach (['had have', 'had had', 'would have had', 'had'] as $answer) {
            QuizQuestionAnswer::create([
                'quiz_question_id' => $question->id, 'answer' => $answer,
                'is_correct_answer' => $answer === $correct,
            ]);
        }

        return $question;
    }

    public function test_questions_are_lettered_and_carry_the_answer_key(): void
    {
        $this->seedQuestion('had had');   // index 1 => 'B'

        $this->getJson('/api/v1/exams/questions?course_id=' . $this->course->id)
            ->assertOk()
            ->assertJsonPath('data.total_questions', 1)
            ->assertJsonPath('data.questions.0.correct_answer', 'B')
            ->assertJsonPath('data.questions.0.options.0.id', 'A')
            ->assertJsonPath('data.questions.0.options.1.text', 'had had');
    }

    public function test_submitting_answers_returns_the_documented_body(): void
    {
        $question = $this->seedQuestion();

        $this->postJson('/api/v1/exams/submit', [
            'exam_id' => $this->course->id,
            'answers' => [['question_id' => $question->id, 'selected_option' => 'B']],
            'time_taken_seconds' => 1200,
        ])->assertOk()->assertJson(['status' => true, 'message' => 'Exam submitted successfully.']);
    }

    public function test_submitting_rejects_a_camelCase_payload(): void
    {
        // The CDC's questionId/selectedOption are deliberately not accepted.
        $this->postJson('/api/v1/exams/submit', [
            'exam_id' => 1,
            'answers' => [['questionId' => 1, 'selectedOption' => 'B']],
            'time_taken_seconds' => 1200,
        ])->assertStatus(422);
    }

    public function test_an_international_exam_request_is_persisted(): void
    {
        $this->postJson('/api/v1/international-exam-request', ['course_id' => $this->course->id])
            ->assertStatus(201);

        $this->assertDatabaseHas('student_international_exam_requests', [
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'status' => 'pending',
        ]);
    }

    public function test_an_international_exam_request_needs_an_enrolment(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/international-exam-request', ['course_id' => $this->course->id])
            ->assertStatus(422);
    }
}
```

- [ ] **Step 11: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/ExamEndpointsTest.php`
Expected: PASS, 5 tests.

- [ ] **Step 12: Commit**

```bash
./vendor/bin/pint app routes
git add app routes/api.php tests
git commit -m "feat(student): exam endpoints - questions, submit, international request

submit has no attempts table to write to, so the payload is validated and
logged. Documented in the spec."
```

---

### Task 9: Sessions — booked, instructors, schedule, book

Endpoints 13–16. The most logic-heavy task: `instructor-schedule` computes free slots from work hours minus bookings minus holidays, and `book-session` writes across two tables.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentSessionServiceInterface.php`
- Create: `app/Services/Student/StudentSessionService.php`
- Create: `app/Decorators/StudentSessionService/CachedStudentSessionService.php`, `LoggedStudentSessionService.php`
- Create: `app/Http/Requests/Student/GetSessionInstructorsRequest.php`, `GetInstructorScheduleRequest.php`, `BookSessionRequest.php`
- Create: `app/Http/Resources/Student/BookedSessionResource.php`, `SessionInstructorResource.php`
- Create: `app/Http/Controllers/Api/Student/SessionController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentSessionServiceTest.php`, `tests/Unit/Decorators/CachedStudentSessionServiceTest.php`, `tests/Feature/Student/SessionEndpointsTest.php`

**Interfaces:**
- Consumes: `TeacherWorkHourSchedule` (autoloadable after Task 1), `Holiday` + branch trait, `StudentSessionReservation::studentCourse()`, `Teacher::workHourSchedules()`.
- Produces:
  - `getBookedSessions(int $studentId): Collection`
  - `getCourseInstructors(int $courseId): Collection` — of `TeacherCourse`
  - `getInstructorSchedule(int $teacherId, ?int $branchId): array` — keys `instructor_id`, `instructor_name`, `available_slots`, `unavailable_dates`
  - `bookSession(int $studentId, array $data): StudentSessionReservation`
  - Version counters `student_sessions_version_{studentId}` and `student_instructor_schedule_version_{teacherId}`, both bumped by `bookSession`.

> **Note against the spec:** §7 listed an `InstructorScheduleResource`. It is not built — `getInstructorSchedule` returns the finished array (slot generation is domain logic, not presentation), so a resource would only pass it through.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentSessionServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\TeacherWorkHourSchedule;
use App\Services\Student\StudentSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentSessionServiceTest extends TestCase
{
    use RefreshDatabase;

    private function teacherAt(Branch $branch): Teacher
    {
        return Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $branch->id])->id,
        ]);
    }

    public function test_instructors_are_listed_from_the_teacher_course_pivot(): void
    {
        $branch  = Branch::factory()->create();
        $course  = Course::factory()->create(['branch_id' => $branch->id]);
        $teacher = $this->teacherAt($branch);

        TeacherCourse::withoutGlobalScopes()->create([
            'teacher_id' => $teacher->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
        ]);

        $instructors = (new StudentSessionService())->getCourseInstructors($course->id);

        $this->assertCount(1, $instructors);
        $this->assertSame($teacher->id, $instructors->first()->teacher_id);
    }

    public function test_available_slots_are_generated_only_on_the_teachers_working_days(): void
    {
        $branch  = Branch::factory()->create();
        $teacher = $this->teacherAt($branch);

        TeacherWorkHourSchedule::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'teacher_id' => $teacher->id,
            'day' => 'Monday', 'start_hour' => '08:00:00', 'end_hour' => '11:00:00',
        ]);

        $schedule = (new StudentSessionService())->getInstructorSchedule($teacher->id, $branch->id);

        $this->assertNotEmpty($schedule['available_slots']);
        foreach ($schedule['available_slots'] as $slot) {
            $this->assertSame('Monday', date('l', strtotime($slot['date'])));
            // 08:00, 09:00, 10:00 — the end hour is exclusive.
            $this->assertSame(['08:00', '09:00', '10:00'], $slot['times']);
        }
    }

    public function test_institute_wide_holidays_appear_in_unavailable_dates(): void
    {
        $branch  = Branch::factory()->create();
        $teacher = $this->teacherAt($branch);
        $date    = now()->addDays(3)->toDateString();

        // branch_id null: the global scope's `where branch_id = X` would hide this row.
        Holiday::withoutGlobalScopes()->create([
            'branch_id' => null, 'holiday_name' => 'National Day',
            'start_date' => $date, 'end_date' => $date,
        ]);

        $schedule = (new StudentSessionService())->getInstructorSchedule($teacher->id, $branch->id);

        $this->assertContains($date, $schedule['unavailable_dates']);
    }

    public function test_booking_creates_the_reservation_and_reuses_the_days_lesson_plan(): void
    {
        $branch  = Branch::factory()->create();
        $course  = Course::factory()->create(['branch_id' => $branch->id]);
        $student = Student::factory()->create();
        $teacher = $this->teacherAt($branch);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'branch_id' => $branch->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 1000,
        ]);

        $service = new StudentSessionService();
        $payload = [
            'course_id' => $course->id, 'instructor_id' => $teacher->id,
            'date' => now()->addDays(2)->toDateString(), 'time' => '10:00',
            'session_type' => 'virtual',
        ];

        $first  = $service->bookSession($student->id, $payload);
        $second = $service->bookSession($student->id, $payload + ['time' => '11:00']);

        $this->assertSame('virtual', $first->session_type);
        // One plan per (teacher, date) — the second booking must not create another.
        $this->assertSame($first->lesson_plan_id, $second->lesson_plan_id);
        $this->assertSame(1, \App\Models\LessonPlan::count());
    }

    public function test_booked_sessions_are_limited_to_the_students_own_enrolments(): void
    {
        $branch  = Branch::factory()->create();
        $course  = Course::factory()->create(['branch_id' => $branch->id]);
        $mine    = Student::factory()->create();
        $other   = Student::factory()->create();
        $teacher = $this->teacherAt($branch);

        foreach ([$mine, $other] as $student) {
            StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $student->id, 'course_id' => $course->id,
                'branch_id' => $branch->id, 'start_date' => now()->toDateString(),
                'paid' => 0, 'total_price' => 1000,
            ]);
        }

        $service = new StudentSessionService();
        $service->bookSession($other->id, [
            'course_id' => $course->id, 'instructor_id' => $teacher->id,
            'date' => now()->addDay()->toDateString(), 'time' => '09:00',
            'session_type' => 'virtual',
        ]);

        $this->assertCount(0, $service->getBookedSessions($mine->id));
        $this->assertCount(1, $service->getBookedSessions($other->id));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentSessionServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentSessionService` not found.

- [ ] **Step 3: Write the interface**

Create `app/Interfaces/StudentInterfaces/StudentSessionServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;

interface StudentSessionServiceInterface
{
    public function getBookedSessions(int $studentId): Collection;

    /** @return Collection<int, \App\Models\TeacherCourse> */
    public function getCourseInstructors(int $courseId): Collection;

    /** @return array{instructor_id:int, instructor_name:?string, available_slots:array, unavailable_dates:array} */
    public function getInstructorSchedule(int $teacherId, ?int $branchId): array;

    /** @param array{course_id:int, instructor_id:int, date:string, time:string, session_type:string} $data */
    public function bookSession(int $studentId, array $data): StudentSessionReservation;
}
```

- [ ] **Step 4: Write the base service**

Create `app/Services/Student/StudentSessionService.php`:

```php
<?php

namespace App\Services\Student;

use App\Interfaces\StudentInterfaces\StudentSessionServiceInterface;
use App\Models\Holiday;
use App\Models\LessonPlan;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\TeacherWorkHourSchedule;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Override;

class StudentSessionService implements StudentSessionServiceInterface
{
    /** How far ahead the booking screen looks. */
    private const SCHEDULE_HORIZON_DAYS = 30;

    #[Override]
    public function getBookedSessions(int $studentId): Collection
    {
        $enrolmentIds = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->pluck('id');

        return StudentSessionReservation::with([
                'lessonPlan.teacher.employee.user',
                'studentCourse.course',
            ])
            ->whereIn('student_course_id', $enrolmentIds)
            ->orderBy('session_date')
            ->get();
    }

    #[Override]
    public function getCourseInstructors(int $courseId): Collection
    {
        // teacher_courses is where a teacher's branch actually lives — `teachers` has none.
        return TeacherCourse::withoutGlobalScopes()
            ->with('teacher.employee.user')
            ->where('course_id', $courseId)
            ->get();
    }

    #[Override]
    public function getInstructorSchedule(int $teacherId, ?int $branchId): array
    {
        $teacher = Teacher::with('employee.user')->find($teacherId);

        $schedules = TeacherWorkHourSchedule::withoutGlobalScopes()
            ->where('teacher_id', $teacherId)
            ->get()
            ->keyBy(fn ($row) => $row->day instanceof \App\Enums\DayOfWeek ? $row->day->value : $row->day);

        // Slots already taken, as 'Y-m-d H:i' strings for direct comparison.
        $taken = StudentSessionReservation::whereHas(
                'lessonPlan', fn ($query) => $query->where('teacher_id', $teacherId)
            )
            ->where('session_date', '>=', now()->startOfDay())
            ->get()
            ->map(fn ($row) => $row->session_date?->format('Y-m-d H:i'))
            ->filter()
            ->all();

        // holidays.branch_id is NULLABLE — a null row is institute-wide. BelongsToBranch
        // emits `where branch_id = X`, which excludes NULL, so the global holidays would
        // vanish. withoutGlobalScopes() plus an explicit OR is the only correct read.
        $holidays = Holiday::withoutGlobalScopes()
            ->where(function ($query) use ($branchId) {
                $query->whereNull('branch_id');
                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->get();

        $unavailable = [];
        foreach ($holidays as $holiday) {
            $cursor = Carbon::parse($holiday->start_date);
            $end    = Carbon::parse($holiday->end_date);
            while ($cursor->lessThanOrEqualTo($end)) {
                $unavailable[] = $cursor->toDateString();
                $cursor->addDay();
            }
        }
        $unavailable = array_values(array_unique($unavailable));

        $slots  = [];
        $cursor = now()->startOfDay();
        for ($day = 0; $day < self::SCHEDULE_HORIZON_DAYS; $day++, $cursor->addDay()) {
            $dayName = $cursor->format('l');

            if (! $schedules->has($dayName) || in_array($cursor->toDateString(), $unavailable, true)) {
                continue;
            }

            $schedule = $schedules->get($dayName);
            $times    = [];

            // Hourly slots; the end hour is exclusive, so 08:00-11:00 gives 08, 09, 10.
            $hour = Carbon::parse($cursor->toDateString() . ' ' . $schedule->start_hour);
            $stop = Carbon::parse($cursor->toDateString() . ' ' . $schedule->end_hour);

            while ($hour->lessThan($stop)) {
                if (! in_array($hour->format('Y-m-d H:i'), $taken, true)) {
                    $times[] = $hour->format('H:i');
                }
                $hour->addHour();
            }

            if ($times !== []) {
                $slots[] = [
                    'date'     => $cursor->toDateString(),
                    'day_name' => $dayName,
                    'times'    => $times,
                ];
            }
        }

        return [
            'instructor_id'     => $teacherId,
            'instructor_name'   => $teacher?->employee?->user?->full_name,
            'available_slots'   => $slots,
            'unavailable_dates' => $unavailable,
        ];
    }

    #[Override]
    public function bookSession(int $studentId, array $data): StudentSessionReservation
    {
        return DB::transaction(function () use ($studentId, $data) {
            $enrolment = StudentCourse::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->where('course_id', $data['course_id'])
                ->firstOrFail();

            $when = Carbon::parse($data['date'] . ' ' . $data['time']);

            // A reservation requires a lesson_plan_id, and lesson_plans is keyed by
            // (teacher, date) — reuse the teacher's plan for that day or open one.
            $lessonPlan = LessonPlan::firstOrCreate([
                'teacher_id' => $data['instructor_id'],
                'plan_date'  => $when->toDateString(),
            ]);

            return StudentSessionReservation::create([
                'lesson_plan_id'    => $lessonPlan->id,
                'student_course_id' => $enrolment->id,
                'session_date'      => $when,
                'dual_session'      => false,
                'is_fixed'          => false,
                'session_type'      => $data['session_type'],
                // The column's enum is ['attended','absent','cancelled'] with no default
                // and no "scheduled" state, so a future session is stored as 'absent'
                // and the API derives its display status from session_date.
                'attended'          => 'absent',   // TODO: Calculate dynamically later
                'session_content'   => null,
            ]);
        });
    }
}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentSessionServiceTest.php`
Expected: PASS, 5 tests.

- [ ] **Step 6: Write the decorator test, then the decorators**

Create `tests/Unit/Decorators/CachedStudentSessionServiceTest.php`:

```php
<?php
namespace Tests\Unit\Decorators;

use App\Decorators\StudentSessionService\CachedStudentSessionService;
use App\Interfaces\StudentInterfaces\StudentSessionServiceInterface;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedStudentSessionServiceTest extends TestCase
{
    public function test_booked_sessions_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(StudentSessionServiceInterface::class);
        $inner->shouldReceive('getBookedSessions')->once()->andReturn(new Collection());

        $decorator = new CachedStudentSessionService($inner);
        $decorator->getBookedSessions(7);
        $decorator->getBookedSessions(7);

        $this->addToAssertionCount(1);
    }

    /** One booking invalidates the student's list AND that instructor's free slots. */
    public function test_booking_bumps_both_version_counters(): void
    {
        $inner = Mockery::mock(StudentSessionServiceInterface::class);
        $inner->shouldReceive('bookSession')->once()->andReturn(new StudentSessionReservation());

        (new CachedStudentSessionService($inner))->bookSession(7, [
            'course_id' => 1, 'instructor_id' => 42,
            'date' => '2026-09-01', 'time' => '10:00', 'session_type' => 'virtual',
        ]);

        $this->assertGreaterThan(1, (int) Cache::get('student_sessions_version_7'));
        $this->assertGreaterThan(1, (int) Cache::get('student_instructor_schedule_version_42'));
    }

    public function test_instructor_lists_are_not_cached(): void
    {
        $inner = Mockery::mock(StudentSessionServiceInterface::class);
        // A two-row pivot lookup is cheaper than a cache round trip.
        $inner->shouldReceive('getCourseInstructors')->twice()->andReturn(new Collection());

        $decorator = new CachedStudentSessionService($inner);
        $decorator->getCourseInstructors(1);
        $decorator->getCourseInstructors(1);

        $this->addToAssertionCount(1);
    }
}
```

Create `app/Decorators/StudentSessionService/CachedStudentSessionService.php`:

```php
<?php

namespace App\Decorators\StudentSessionService;

use App\Interfaces\StudentInterfaces\StudentSessionServiceInterface;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentSessionService implements StudentSessionServiceInterface
{
    public function __construct(private StudentSessionServiceInterface $innerService) {}

    public function getBookedSessions(int $studentId): Collection
    {
        $version = (int) Cache::get("student_sessions_version_{$studentId}", 1);

        return Cache::remember("student_booked_sessions_v{$version}_{$studentId}", 3600,
            fn () => $this->innerService->getBookedSessions($studentId));
    }

    public function getCourseInstructors(int $courseId): Collection
    {
        // Deliberately uncached: a two-row pivot lookup is cheaper than the round trip.
        return $this->innerService->getCourseInstructors($courseId);
    }

    public function getInstructorSchedule(int $teacherId, ?int $branchId): array
    {
        $version = (int) Cache::get("student_instructor_schedule_version_{$teacherId}", 1);
        $scope   = $branchId === null ? 'all' : (string) $branchId;

        return Cache::remember("student_instructor_schedule_v{$version}_{$teacherId}_{$scope}", 3600,
            fn () => $this->innerService->getInstructorSchedule($teacherId, $branchId));
    }

    public function bookSession(int $studentId, array $data): StudentSessionReservation
    {
        $result = $this->innerService->bookSession($studentId, $data);

        // A booking changes two things: the student's own list, and the free slots
        // every other student sees for that instructor.
        $this->bump("student_sessions_version_{$studentId}");
        $this->bump("student_instructor_schedule_version_{$data['instructor_id']}");

        return $result;
    }

    /**
     * add() first: increment() on a missing key lands on 1, the same value the read
     * default uses, so the first write would otherwise leave the cache live.
     */
    private function bump(string $key): void
    {
        Cache::add($key, 1, 3600);
        Cache::increment($key);
    }
}
```

Create `app/Decorators/StudentSessionService/LoggedStudentSessionService.php`:

```php
<?php

namespace App\Decorators\StudentSessionService;

use App\Interfaces\StudentInterfaces\StudentSessionServiceInterface;
use App\Models\StudentSessionReservation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentSessionService implements StudentSessionServiceInterface
{
    public function __construct(private StudentSessionServiceInterface $innerService) {}

    public function getBookedSessions(int $studentId): Collection
    {
        return $this->trace("Fetching booked sessions for Student ID: {$studentId}",
            fn () => $this->innerService->getBookedSessions($studentId));
    }

    public function getCourseInstructors(int $courseId): Collection
    {
        return $this->trace("Fetching instructors for Course ID: {$courseId}",
            fn () => $this->innerService->getCourseInstructors($courseId));
    }

    public function getInstructorSchedule(int $teacherId, ?int $branchId): array
    {
        return $this->trace("Fetching schedule for Teacher ID: {$teacherId}",
            fn () => $this->innerService->getInstructorSchedule($teacherId, $branchId));
    }

    public function bookSession(int $studentId, array $data): StudentSessionReservation
    {
        return $this->trace(
            "Booking a session for Student ID: {$studentId} with Teacher ID: {$data['instructor_id']}",
            fn () => $this->innerService->bookSession($studentId, $data)
        );
    }

    private function trace(string $message, callable $call): mixed
    {
        $start = microtime(true);
        Log::info("[StudentSessionService] {$message}");

        try {
            $result = $call();
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentSessionService] Done: {$message} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentSessionService] FAILED: {$message}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Decorators/CachedStudentSessionServiceTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 7: Write the three requests**

Create `app/Http/Requests/Student/GetSessionInstructorsRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class GetSessionInstructorsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['course_id' => 'required|integer|exists:courses,id'];
    }
}
```

Create `app/Http/Requests/Student/GetInstructorScheduleRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class GetInstructorScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['instructor_id' => 'required|integer|exists:teachers,id'];
    }
}
```

Create `app/Http/Requests/Student/BookSessionRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class BookSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The CDC sends `type: "virtual" | "physical"` and an Arabic-formatted time
     * ("10:00 صباحاً"). The column's enum is ['virtual','on-site'] and the time has to
     * be parseable, so the API takes `session_type` and a 24-hour `time`.
     */
    public function rules(): array
    {
        return [
            'course_id'     => 'required|integer|exists:courses,id',
            'instructor_id' => 'required|integer|exists:teachers,id',
            'date'          => 'required|date_format:Y-m-d|after_or_equal:today',
            'time'          => 'required|date_format:H:i',
            'session_type'  => 'required|in:virtual,on-site',
        ];
    }
}
```

- [ ] **Step 8: Write the two resources**

Create `app/Http/Resources/Student/BookedSessionResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookedSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'title'      => $this->studentCourse?->course?->course_name,
            'instructor' => $this->lessonPlan?->teacher?->employee?->user?->full_name,
            'date'       => $this->session_date?->toDateString(),
            'time'       => $this->session_date?->format('H:i'),
            // The column's own value: ['virtual','on-site']. The CDC calls the second
            // one "physical"; the DB spelling is what ships.
            'type'       => $this->session_type,
            'status'     => $this->status(),
            'location'   => null,                      // TODO: Calculate dynamically later
            'zoom_link'  => null,                      // TODO: Calculate dynamically later
        ];
    }

    /**
     * `attended` has no "scheduled" state, so a future session reads as 'absent' in the
     * database. Display status is derived from the clock instead.
     */
    private function status(): string
    {
        $when = $this->session_date;

        if ($when === null) {
            return 'unknown';
        }

        if ($when->isFuture()) {
            // Within the hour counts as in progress.
            return $when->diffInMinutes(now()) <= 60 ? 'active' : 'upcoming';
        }

        return $this->attended === 'attended' ? 'completed' : $this->attended;
    }
}
```

Create `app/Http/Resources/Student/SessionInstructorResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SessionInstructorResource extends JsonResource
{
    /** Wraps a TeacherCourse pivot row, so the teacher hangs off ->teacher. */
    public function toArray(Request $request): array
    {
        return [
            'id'   => $this->teacher_id,
            'name' => $this->teacher?->employee?->user?->full_name,
        ];
    }
}
```

- [ ] **Step 9: Write the controller**

Create `app/Http/Controllers/Api/Student/SessionController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\BookSessionRequest;
use App\Http\Requests\Student\GetInstructorScheduleRequest;
use App\Http\Requests\Student\GetSessionInstructorsRequest;
use App\Http\Resources\Student\BookedSessionResource;
use App\Http\Resources\Student\SessionInstructorResource;
use App\Interfaces\StudentInterfaces\StudentSessionServiceInterface;
use App\Models\Course;
use App\Traits\ResolvesStudentContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentSessionServiceInterface $sessionService) {}

    public function booked(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Booked sessions retrieved successfully.',
            'data'    => [
                'sessions' => BookedSessionResource::collection(
                    $this->sessionService->getBookedSessions($student->id)
                ),
            ],
        ], 200);
    }

    public function instructors(GetSessionInstructorsRequest $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $courseId    = (int) $request->validated()['course_id'];
        $instructors = $this->sessionService->getCourseInstructors($courseId);

        return response()->json([
            'status'  => true,
            'message' => 'Available instructors retrieved successfully.',
            'data'    => [
                'course_id'    => $courseId,
                'course_title' => Course::withoutGlobalScopes()->find($courseId)?->course_name,
                'instructors'  => SessionInstructorResource::collection($instructors),
            ],
        ], 200);
    }

    public function instructorSchedule(GetInstructorScheduleRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Instructor availability retrieved successfully.',
            'data'    => $this->sessionService->getInstructorSchedule(
                (int) $request->validated()['instructor_id'],
                $this->resolveStudentBranchId($student)
            ),
        ], 200);
    }

    public function book(BookSessionRequest $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        try {
            $reservation = $this->sessionService->bookSession($student->id, $request->validated());
        } catch (ModelNotFoundException) {
            return $this->notEnrolledResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Booking created successfully.',
            'data'    => [
                'booking' => new BookedSessionResource(
                    $reservation->load(['lessonPlan.teacher.employee.user', 'studentCourse.course'])
                ),
            ],
        ], 201);
    }
}
```

- [ ] **Step 10: Register the binding and the routes**

`app/Providers/AppServiceProvider.php`:

```php
use App\Decorators\StudentSessionService\CachedStudentSessionService;
use App\Decorators\StudentSessionService\LoggedStudentSessionService;
use App\Interfaces\StudentInterfaces\StudentSessionServiceInterface;
use App\Services\Student\StudentSessionService;
```

```php
        $this->app->bind(StudentSessionServiceInterface::class, function ($app) {
            return new LoggedStudentSessionService(
                new CachedStudentSessionService($app->make(StudentSessionService::class))
            );
        });
```

`routes/api.php` — add `use App\Http\Controllers\Api\Student\SessionController;` and, inside the `v1` group:

```php
        Route::get('/booked-sessions', [SessionController::class, 'booked']);
        Route::get('/session-instructors', [SessionController::class, 'instructors']);
        Route::get('/instructor-schedule', [SessionController::class, 'instructorSchedule']);
        Route::post('/book-session', [SessionController::class, 'book']);
```

- [ ] **Step 11: Write the feature test**

Create `tests/Feature/Student/SessionEndpointsTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\TeacherWorkHourSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SessionEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Student $student;
    private Branch $branch;
    private Course $course;
    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user    = User::factory()->create();
        $this->student = Student::factory()->create(['user_id' => $this->user->id]);
        $this->branch  = Branch::factory()->create();
        $this->course  = Course::factory()->create(['branch_id' => $this->branch->id]);
        $this->teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        TeacherCourse::withoutGlobalScopes()->create([
            'teacher_id' => $this->teacher->id, 'course_id' => $this->course->id,
            'branch_id'  => $this->branch->id,
        ]);

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'branch_id'  => $this->branch->id, 'start_date' => now()->toDateString(),
            'paid' => 0, 'total_price' => 1000,
        ]);

        Sanctum::actingAs($this->user);
    }

    public function test_instructors_are_listed_for_a_course(): void
    {
        $this->getJson('/api/v1/session-instructors?course_id=' . $this->course->id)
            ->assertOk()
            ->assertJsonPath('data.course_id', $this->course->id)
            ->assertJsonCount(1, 'data.instructors')
            ->assertJsonPath('data.instructors.0.id', $this->teacher->id);
    }

    public function test_the_schedule_lists_free_slots_and_blocked_dates(): void
    {
        TeacherWorkHourSchedule::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'teacher_id' => $this->teacher->id,
            'day' => now()->addDay()->format('l'),
            'start_hour' => '08:00:00', 'end_hour' => '10:00:00',
        ]);

        $this->getJson('/api/v1/instructor-schedule?instructor_id=' . $this->teacher->id)
            ->assertOk()
            ->assertJsonStructure(['data' => ['instructor_id', 'instructor_name',
                                              'available_slots', 'unavailable_dates']])
            ->assertJsonPath('data.available_slots.0.times', ['08:00', '09:00']);
    }

    public function test_booking_a_session_persists_it_and_returns_the_booking(): void
    {
        $date = now()->addDays(2)->toDateString();

        $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => $date, 'time' => '10:00', 'session_type' => 'virtual',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.booking.status', 'upcoming')
            ->assertJsonPath('data.booking.type', 'virtual');

        $this->assertDatabaseHas('lesson_plans', ['teacher_id' => $this->teacher->id]);
        $this->assertDatabaseCount('student_session_reservations', 1);
    }

    public function test_booking_rejects_a_session_type_the_column_cannot_store(): void
    {
        // The CDC's "physical" is not the column's spelling ('on-site').
        $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => now()->addDay()->toDateString(), 'time' => '10:00',
            'session_type' => 'physical',
        ])->assertStatus(422);
    }

    public function test_booked_sessions_come_back_nested_under_sessions(): void
    {
        $this->postJson('/api/v1/book-session', [
            'course_id' => $this->course->id, 'instructor_id' => $this->teacher->id,
            'date' => now()->addDays(3)->toDateString(), 'time' => '09:00',
            'session_type' => 'on-site',
        ])->assertStatus(201);

        $this->getJson('/api/v1/booked-sessions')
            ->assertOk()
            ->assertJsonCount(1, 'data.sessions')
            ->assertJsonStructure(['data' => ['sessions' => [['id', 'title', 'instructor', 'date',
                                                              'time', 'type', 'status',
                                                              'location', 'zoom_link']]]]);
    }
}
```

- [ ] **Step 12: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/SessionEndpointsTest.php`
Expected: PASS, 5 tests.

- [ ] **Step 13: Commit**

```bash
./vendor/bin/pint app routes
git add app routes/api.php tests
git commit -m "feat(student): session endpoints - booked, instructors, schedule, book"
```

---

### Task 10: Profile — show and update

Endpoints 17–18.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentProfileServiceInterface.php`
- Create: `app/Services/Student/StudentProfileService.php`
- Create: `app/Decorators/StudentProfileService/CachedStudentProfileService.php`, `LoggedStudentProfileService.php`
- Create: `app/Http/Requests/Student/UpdateStudentProfileRequest.php`
- Create: `app/Http/Resources/Student/StudentProfileResource.php`, `StudentCertificateResource.php`
- Create: `app/Http/Controllers/Api/Student/ProfileController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentProfileServiceTest.php`, `tests/Feature/Student/ProfileEndpointsTest.php`

**Interfaces:**
- Consumes: `FileStorageServiceInterface::store(UploadedFile, string): string` and `delete(string): bool` (existing), `Student::certificateRequests()` (Task 1).
- Produces:
  - `getProfile(int $studentId): array` — keys `user`, `certificates`, `completed_count`
  - `updateProfile(int $userId, array $data, ?UploadedFile $avatar): User`
  - Cache key `student_profile_{userId}`, dropped on update.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentProfileServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Student\StudentProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): StudentProfileService
    {
        return new StudentProfileService(new FileStorageService());
    }

    public function test_the_profile_counts_only_finished_courses(): void
    {
        $student = Student::factory()->create();
        $branch  = Branch::factory()->create();

        foreach ([true, true, false] as $ended) {
            StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $student->id, 'branch_id' => $branch->id,
                'course_id'  => Course::factory()->create(['branch_id' => $branch->id])->id,
                'start_date' => now()->toDateString(), 'ended' => $ended,
                'paid' => 0, 'total_price' => 100,
            ]);
        }

        $this->assertSame(2, $this->service()->getProfile($student->id)['completed_count']);
    }

    public function test_certificates_are_read_through_the_students_enrolments(): void
    {
        $student   = Student::factory()->create();
        $branch    = Branch::factory()->create();
        $enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => $branch->id,
            'course_id'  => Course::factory()->create(['branch_id' => $branch->id])->id,
            'start_date' => now()->toDateString(), 'ended' => true,
            'paid' => 0, 'total_price' => 100,
        ]);

        StudentCertificateRequest::withoutGlobalScopes()->create([
            'student_course_id' => $enrolment->id, 'branch_id' => $branch->id,
            'price' => 25000, 'status' => 'received',
        ]);

        $this->assertCount(1, $this->service()->getProfile($student->id)['certificates']);
    }

    public function test_updating_replaces_the_avatar_and_removes_the_old_file(): void
    {
        Storage::fake('public');

        $user = User::factory()->create(['first_name' => 'Old', 'last_name' => 'Name']);

        $updated = $this->service()->updateProfile(
            $user->id,
            ['first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '+963933123456'],
            UploadedFile::fake()->image('avatar.jpg')
        );

        $this->assertSame('Omar', $updated->first_name);
        $this->assertSame('+963933123456', $updated->phone_number);
        $this->assertNotNull($updated->profile_image);
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }

    public function test_updating_without_an_avatar_leaves_the_existing_one(): void
    {
        $user = User::factory()->create(['profile_image' => 'https://example.test/old.jpg']);

        $updated = $this->service()->updateProfile(
            $user->id, ['first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '1'], null
        );

        $this->assertSame('https://example.test/old.jpg', $updated->profile_image);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentProfileServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentProfileService` not found.

- [ ] **Step 3: Write the interface and base service**

Create `app/Interfaces/StudentInterfaces/StudentProfileServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use App\Models\User;
use Illuminate\Http\UploadedFile;

interface StudentProfileServiceInterface
{
    /** @return array{user: User, certificates: \Illuminate\Support\Collection, completed_count: int} */
    public function getProfile(int $studentId): array;

    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User;
}
```

Create `app/Services/Student/StudentProfileService.php`:

```php
<?php

namespace App\Services\Student;

use App\Interfaces\FileStorageServiceInterface;
use App\Interfaces\StudentInterfaces\StudentProfileServiceInterface;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Override;

class StudentProfileService implements StudentProfileServiceInterface
{
    public function __construct(private readonly FileStorageServiceInterface $fileStorage) {}

    #[Override]
    public function getProfile(int $studentId): array
    {
        $student = Student::with('user')->findOrFail($studentId);

        $enrolmentIds = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->pluck('id');

        return [
            'user'            => $student->user,
            // student_certificate_requests keys off student_course, not student.
            'certificates'    => StudentCertificateRequest::withoutGlobalScopes()
                ->whereIn('student_course_id', $enrolmentIds)
                ->orderByDesc('id')
                ->get(),
            'completed_count' => StudentCourse::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->where('ended', true)
                ->count(),
        ];
    }

    #[Override]
    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User
    {
        $user = User::findOrFail($userId);

        $user->update([
            'first_name'   => $data['first_name'],
            'last_name'    => $data['last_name'],
            'phone_number' => $data['phone_number'],
        ]);

        if ($avatar !== null) {
            $old = $user->profile_image;

            // Store first, then drop the old one: if the store throws, the user keeps
            // the avatar they already had. Same order as ProfileService::updateAvatar.
            $user->update(['profile_image' => $this->fileStorage->store($avatar, 'avatars')]);

            if ($old) {
                $this->fileStorage->delete($old);
            }
        }

        return $user->fresh();
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentProfileServiceTest.php`
Expected: PASS, 4 tests.

- [ ] **Step 5: Write the two decorators**

Create `app/Decorators/StudentProfileService/CachedStudentProfileService.php`:

```php
<?php

namespace App\Decorators\StudentProfileService;

use App\Interfaces\StudentInterfaces\StudentProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

class CachedStudentProfileService implements StudentProfileServiceInterface
{
    public function __construct(private StudentProfileServiceInterface $innerService) {}

    public function getProfile(int $studentId): array
    {
        return Cache::remember("student_profile_{$studentId}", 3600,
            fn () => $this->innerService->getProfile($studentId));
    }

    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User
    {
        $result = $this->innerService->updateProfile($userId, $data, $avatar);

        // The read is keyed by student id, the write by user id — they are different
        // numbers, so the student row is what maps one to the other.
        if ($studentId = $result->student?->id) {
            Cache::forget("student_profile_{$studentId}");
        }

        return $result;
    }
}
```

Create `app/Decorators/StudentProfileService/LoggedStudentProfileService.php`:

```php
<?php

namespace App\Decorators\StudentProfileService;

use App\Interfaces\StudentInterfaces\StudentProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class LoggedStudentProfileService implements StudentProfileServiceInterface
{
    public function __construct(private StudentProfileServiceInterface $innerService) {}

    public function getProfile(int $studentId): array
    {
        $start = microtime(true);
        Log::info("[StudentProfileService] Fetching profile for Student ID: {$studentId}");

        try {
            $result = $this->innerService->getProfile($studentId);
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentProfileService] Fetched profile for Student ID: {$studentId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentProfileService] FAILED to fetch profile for Student ID: {$studentId}. Error: " . $e->getMessage());
            throw $e;
        }
    }

    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User
    {
        $start = microtime(true);
        Log::info("[StudentProfileService] Updating profile for User ID: {$userId}");

        try {
            $result = $this->innerService->updateProfile($userId, $data, $avatar);
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentProfileService] Updated profile for User ID: {$userId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentProfileService] FAILED to update profile for User ID: {$userId}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

- [ ] **Step 6: Write the request and resources**

Create `app/Http/Requests/Student/UpdateStudentProfileRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStudentProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The CDC sends a single `name` field, but `users` stores first/middle/last, and
     * splitting a free-text name is guesswork — the API takes the parts instead.
     */
    public function rules(): array
    {
        return [
            'first_name'   => 'required|string|max:255',
            'last_name'    => 'required|string|max:255',
            'phone_number' => 'required|string|max:30',
            'avatar'       => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
        ];
    }
}
```

Create `app/Http/Resources/Student/StudentCertificateResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentCertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'    => $this->id,
            'title' => 'Certificate of Completion',        // TODO: Calculate dynamically later
            // delivered_at is when they actually got it; fall back to when it was asked for.
            'date'  => ($this->delivered_at ?? $this->created_at)?->format('j M, Y'),
        ];
    }
}
```

Create `app/Http/Resources/Student/StudentProfileResource.php` — wraps the `User`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentProfileResource extends JsonResource
{
    public function __construct($resource, private readonly int $completedCount = 0)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'name'              => $this->full_name,
            'email'             => $this->email,
            'phone'             => $this->phone_number,
            'avatar'            => $this->profile_image,
            'level'             => 'Level B2 - Advanced',   // TODO: Calculate dynamically later
            'courses_completed' => $this->completedCount,
        ];
    }
}
```

- [ ] **Step 7: Write the controller**

Create `app/Http/Controllers/Api/Student/ProfileController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\UpdateStudentProfileRequest;
use App\Http\Resources\Student\StudentCertificateResource;
use App\Http\Resources\Student\StudentProfileResource;
use App\Interfaces\StudentInterfaces\StudentProfileServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentProfileServiceInterface $profileService) {}

    public function show(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $profile = $this->profileService->getProfile($student->id);

        return response()->json([
            'status'  => true,
            'message' => 'User profile retrieved successfully.',
            'data'    => [
                'user'         => new StudentProfileResource(
                    $profile['user'], $profile['completed_count']
                ),
                'certificates' => StudentCertificateResource::collection($profile['certificates']),
            ],
        ], 200);
    }

    public function update(UpdateStudentProfileRequest $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $this->profileService->updateProfile(
            $request->user()->id, $request->validated(), $request->file('avatar')
        );

        return response()->json([
            'status'  => true,
            'message' => 'Profile updated successfully.',
        ], 200);
    }
}
```

- [ ] **Step 8: Register the binding and the routes**

`app/Providers/AppServiceProvider.php`:

```php
use App\Decorators\StudentProfileService\CachedStudentProfileService;
use App\Decorators\StudentProfileService\LoggedStudentProfileService;
use App\Interfaces\StudentInterfaces\StudentProfileServiceInterface;
use App\Services\Student\StudentProfileService;
```

```php
        $this->app->bind(StudentProfileServiceInterface::class, function ($app) {
            return new LoggedStudentProfileService(
                new CachedStudentProfileService($app->make(StudentProfileService::class))
            );
        });
```

`routes/api.php` — add `use App\Http\Controllers\Api\Student\ProfileController as StudentProfileController;` (the Admin `ProfileController` is already imported) and, inside the `v1` group:

```php
        Route::get('/profile', [StudentProfileController::class, 'show']);
        // PUT is what the contract documents, but PHP does not populate $_FILES on PUT,
        // so the avatar upload only works over POST. Both verbs hit the same handler.
        Route::match(['put', 'post'], '/update-profile', [StudentProfileController::class, 'update']);
```

- [ ] **Step 9: Write the feature test**

Create `tests/Feature/Student/ProfileEndpointsTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_profile_builds_a_name_from_the_three_columns(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Omar', 'middle_name' => 'Khaled', 'last_name' => 'Alhadi',
        ]);
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Omar Khaled Alhadi')
            ->assertJsonPath('data.user.courses_completed', 0)
            ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email', 'phone',
                                                         'avatar', 'level', 'courses_completed'],
                                              'certificates']]);
    }

    public function test_updating_over_post_stores_the_avatar(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->post('/api/v1/update-profile', [
            'first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '+963933123456',
            'avatar' => UploadedFile::fake()->image('me.jpg'),
        ])->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'first_name' => 'Omar']);
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }

    public function test_updating_over_put_works_for_the_text_fields(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/update-profile', [
            'first_name' => 'Omar', 'last_name' => 'Alhadi', 'phone_number' => '+963933123456',
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'last_name' => 'Alhadi']);
    }

    public function test_updating_rejects_a_missing_name(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/update-profile', ['phone_number' => '1'])->assertStatus(422);
    }
}
```

- [ ] **Step 10: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/ProfileEndpointsTest.php`
Expected: PASS, 4 tests.

- [ ] **Step 11: Commit**

```bash
./vendor/bin/pint app routes
git add app routes/api.php tests
git commit -m "feat(student): profile endpoints - show and update"
```

---

### Task 11: Tools — flashcard and class summaries

Endpoint 19. Half real, half stub.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentToolsServiceInterface.php`
- Create: `app/Services/Student/StudentToolsService.php`
- Create: `app/Decorators/StudentToolsService/CachedStudentToolsService.php`, `LoggedStudentToolsService.php`
- Create: `app/Http/Resources/Student/ClassSummaryResource.php`
- Create: `app/Http/Controllers/Api/Student/ToolsController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentToolsServiceTest.php`, `tests/Feature/Student/ToolsEndpointTest.php`

**Interfaces:**
- Consumes: `StudentSessionSummary`, `StudentSessionReservation::summary()`, `StudentCourse::reservations()` (Task 1).
- Produces: `getClassSummaries(int $studentId): Collection`; cache key `student_tools_{studentId}`.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentToolsServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Course;
use App\Models\LessonPlan;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\StudentSessionSummary;
use App\Services\Student\StudentToolsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentToolsServiceTest extends TestCase
{
    use RefreshDatabase;

    private function summaryFor(Student $student, string $text): void
    {
        $branch    = Branch::factory()->create();
        $enrolment = StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => $branch->id,
            'course_id'  => Course::factory()->create(['branch_id' => $branch->id])->id,
            'start_date' => now()->toDateString(), 'paid' => 0, 'total_price' => 100,
        ]);

        $reservation = StudentSessionReservation::create([
            'lesson_plan_id' => LessonPlan::factory()->create()->id,
            'student_course_id' => $enrolment->id, 'session_date' => now()->subDay(),
            'dual_session' => false, 'is_fixed' => true,
            'session_type' => 'virtual', 'attended' => 'attended',
        ]);

        StudentSessionSummary::withoutGlobalScopes()->create([
            'student_session_reservation_id' => $reservation->id,
            'branch_id' => $branch->id, 'summary' => $text,
        ]);
    }

    public function test_summaries_are_returned_for_the_students_own_sessions(): void
    {
        $student = Student::factory()->create();
        $this->summaryFor($student, 'Business English Vocabulary');

        $summaries = (new StudentToolsService())->getClassSummaries($student->id);

        $this->assertCount(1, $summaries);
        $this->assertSame('Business English Vocabulary', $summaries->first()->summary);
    }

    public function test_another_students_summaries_are_not_visible(): void
    {
        $mine = Student::factory()->create();
        $this->summaryFor(Student::factory()->create(), 'Not mine');

        $this->assertCount(0, (new StudentToolsService())->getClassSummaries($mine->id));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentToolsServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentToolsService` not found.

- [ ] **Step 3: Write the interface, service and decorators**

Create `app/Interfaces/StudentInterfaces/StudentToolsServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use Illuminate\Database\Eloquent\Collection;

interface StudentToolsServiceInterface
{
    public function getClassSummaries(int $studentId): Collection;
}
```

Create `app/Services/Student/StudentToolsService.php`:

```php
<?php

namespace App\Services\Student;

use App\Interfaces\StudentInterfaces\StudentToolsServiceInterface;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\StudentSessionSummary;
use Illuminate\Database\Eloquent\Collection;
use Override;

class StudentToolsService implements StudentToolsServiceInterface
{
    #[Override]
    public function getClassSummaries(int $studentId): Collection
    {
        // student_session_summaries -> reservation -> student_course -> student.
        // The summary table stores neither student_id nor student_course_id.
        $enrolmentIds = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->pluck('id');

        $reservationIds = StudentSessionReservation::whereIn('student_course_id', $enrolmentIds)
            ->pluck('id');

        return StudentSessionSummary::withoutGlobalScopes()
            ->with('reservation.studentCourse.course.level')
            ->whereIn('student_session_reservation_id', $reservationIds)
            ->orderByDesc('id')
            ->get();
    }
}
```

Create `app/Decorators/StudentToolsService/CachedStudentToolsService.php`:

```php
<?php

namespace App\Decorators\StudentToolsService;

use App\Interfaces\StudentInterfaces\StudentToolsServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentToolsService implements StudentToolsServiceInterface
{
    public function __construct(private StudentToolsServiceInterface $innerService) {}

    public function getClassSummaries(int $studentId): Collection
    {
        // Summaries are written by teachers, not by anything on this service, so a
        // plain per-student key needs no invalidation.
        return Cache::remember("student_tools_{$studentId}", 3600,
            fn () => $this->innerService->getClassSummaries($studentId));
    }
}
```

Create `app/Decorators/StudentToolsService/LoggedStudentToolsService.php`:

```php
<?php

namespace App\Decorators\StudentToolsService;

use App\Interfaces\StudentInterfaces\StudentToolsServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentToolsService implements StudentToolsServiceInterface
{
    public function __construct(private StudentToolsServiceInterface $innerService) {}

    public function getClassSummaries(int $studentId): Collection
    {
        $start = microtime(true);
        Log::info("[StudentToolsService] Fetching class summaries for Student ID: {$studentId}");

        try {
            $result = $this->innerService->getClassSummaries($studentId);
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentToolsService] Fetched class summaries for Student ID: {$studentId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentToolsService] FAILED for Student ID: {$studentId}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

Add `StudentSessionSummary::reservation()` if it is missing — the earlier grep showed it present; confirm it points at `StudentSessionReservation::class, 'student_session_reservation_id'`.

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentToolsServiceTest.php`
Expected: PASS, 2 tests.

- [ ] **Step 5: Write the resource and controller**

Create `app/Http/Resources/Student/ClassSummaryResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClassSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $course = $this->reservation?->studentCourse?->course;

        return [
            'id'          => $this->id,
            'date'        => $this->reservation?->session_date?->format('F j, Y'),
            'level'       => $course?->level?->name,
            'level_color' => '#8B5CF6',                       // TODO: Calculate dynamically later
            'title'       => $course?->course_name,
            'description' => $this->summary,
        ];
    }
}
```

Create `app/Http/Controllers/Api/Student/ToolsController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\ClassSummaryResource;
use App\Interfaces\StudentInterfaces\StudentToolsServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ToolsController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(private readonly StudentToolsServiceInterface $toolsService) {}

    public function index(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Tools data retrieved successfully.',
            'data'    => [
                // TODO: Calculate dynamically later — no flashcard table exists anywhere
                // in the schema, so the whole block is fixed.
                'active_flashcard' => [
                    'id'                  => 1,
                    'card_number'         => 12,
                    'total_cards'         => 45,
                    'question'            => "What is the correct translation for 'Architectural Balance' in French?",
                    'options'             => [
                        ['id' => 'A', 'text' => 'Equilibre architectural'],
                        ['id' => 'B', 'text' => 'Structure moderne'],
                        ['id' => 'C', 'text' => 'Design urbain'],
                        ['id' => 'D', 'text' => 'Esthétique spatiale'],
                    ],
                    'correct_answer'      => 'A',
                    'correct_answer_text' => 'Equilibre architectural',
                ],
                'class_summaries'  => ClassSummaryResource::collection(
                    $this->toolsService->getClassSummaries($student->id)
                ),
            ],
        ], 200);
    }
}
```

- [ ] **Step 6: Register the binding and the route**

`app/Providers/AppServiceProvider.php`:

```php
use App\Decorators\StudentToolsService\CachedStudentToolsService;
use App\Decorators\StudentToolsService\LoggedStudentToolsService;
use App\Interfaces\StudentInterfaces\StudentToolsServiceInterface;
use App\Services\Student\StudentToolsService;
```

```php
        $this->app->bind(StudentToolsServiceInterface::class, function ($app) {
            return new LoggedStudentToolsService(
                new CachedStudentToolsService($app->make(StudentToolsService::class))
            );
        });
```

`routes/api.php` — add `use App\Http\Controllers\Api\Student\ToolsController;` and, inside the `v1` group:

```php
        Route::get('/tools', [ToolsController::class, 'index']);
```

- [ ] **Step 7: Write the feature test**

Create `tests/Feature/Student/ToolsEndpointTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ToolsEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_tools_returns_the_stubbed_flashcard_and_an_empty_summary_list(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/tools')
            ->assertOk()
            ->assertJsonPath('data.active_flashcard.correct_answer', 'A')
            ->assertJsonCount(4, 'data.active_flashcard.options')
            ->assertJsonCount(0, 'data.class_summaries')
            ->assertJsonStructure(['data' => ['active_flashcard' => ['id', 'card_number',
                                                                     'total_cards', 'question',
                                                                     'options', 'correct_answer',
                                                                     'correct_answer_text'],
                                              'class_summaries']]);
    }

    public function test_tools_is_refused_for_a_non_student(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/tools')->assertStatus(403);
    }
}
```

- [ ] **Step 8: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/ToolsEndpointTest.php`
Expected: PASS, 2 tests.

- [ ] **Step 9: Commit**

```bash
./vendor/bin/pint app routes
git add app routes/api.php tests
git commit -m "feat(student): tools endpoint - class summaries plus a stubbed flashcard"
```

---

### Task 12: Notifications and FCM token

Endpoints 20–21. The last service.

**Files:**
- Create: `app/Interfaces/StudentInterfaces/StudentNotificationServiceInterface.php`
- Create: `app/Services/Student/StudentNotificationService.php`
- Create: `app/Decorators/StudentNotificationService/CachedStudentNotificationService.php`, `LoggedStudentNotificationService.php`
- Create: `app/Http/Requests/Student/StoreFcmTokenRequest.php`
- Create: `app/Http/Resources/Student/StudentNotificationResource.php`
- Create: `app/Http/Controllers/Api/Student/NotificationController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Unit/Services/Student/StudentNotificationServiceTest.php`, `tests/Feature/Student/NotificationEndpointsTest.php`

**Interfaces:**
- Consumes: `Student::alerts()` (Task 1).
- Produces:
  - `getNotifications(int $studentId): Collection`
  - `storeFcmToken(int $userId, string $token): void` — logs only; `users` has no column
  - Cache key `student_notifications_{studentId}`.

- [ ] **Step 1: Write the failing service test**

Create `tests/Unit/Services/Student/StudentNotificationServiceTest.php`:

```php
<?php
namespace Tests\Unit\Services\Student;

use App\Models\Branch;
use App\Models\Student;
use App\Models\StudentAlert;
use App\Models\User;
use App\Services\Student\StudentNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StudentNotificationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_alerts_are_returned_newest_first_for_that_student_only(): void
    {
        $branch = Branch::factory()->create();
        $mine   = Student::factory()->create();
        $other  = Student::factory()->create();

        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $mine->id, 'branch_id' => $branch->id,
            'alert' => 'Older', 'created_at' => now()->subDay(),
        ]);
        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $mine->id, 'branch_id' => $branch->id, 'alert' => 'Newer',
        ]);
        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $other->id, 'branch_id' => $branch->id, 'alert' => 'Not mine',
        ]);

        $alerts = (new StudentNotificationService())->getNotifications($mine->id);

        $this->assertCount(2, $alerts);
        $this->assertSame('Newer', $alerts->first()->alert);
    }

    /** `users` has no fcm_token column, so the value is logged and discarded. */
    public function test_the_fcm_token_is_logged_rather_than_stored(): void
    {
        Log::shouldReceive('info')->once()->withArgs(
            fn (string $message) => str_contains($message, 'FCM token')
        );

        (new StudentNotificationService())->storeFcmToken(User::factory()->create()->id, 'abc123');

        $this->addToAssertionCount(1);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentNotificationServiceTest.php`
Expected: FAIL — `App\Services\Student\StudentNotificationService` not found.

- [ ] **Step 3: Write the interface, service and decorators**

Create `app/Interfaces/StudentInterfaces/StudentNotificationServiceInterface.php`:

```php
<?php

namespace App\Interfaces\StudentInterfaces;

use Illuminate\Database\Eloquent\Collection;

interface StudentNotificationServiceInterface
{
    public function getNotifications(int $studentId): Collection;

    /** `users` has no fcm_token column — the value is logged, not stored. */
    public function storeFcmToken(int $userId, string $token): void;
}
```

Create `app/Services/Student/StudentNotificationService.php`:

```php
<?php

namespace App\Services\Student;

use App\Interfaces\StudentInterfaces\StudentNotificationServiceInterface;
use App\Models\StudentAlert;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Override;

class StudentNotificationService implements StudentNotificationServiceInterface
{
    #[Override]
    public function getNotifications(int $studentId): Collection
    {
        return StudentAlert::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->orderByDesc('created_at')
            ->get();
    }

    #[Override]
    public function storeFcmToken(int $userId, string $token): void
    {
        // TODO: Calculate dynamically later — `users` has no fcm_token column and no
        // migration may be added, so the token is logged and discarded.
        Log::info('[StudentNotificationService] FCM token received', [
            'user_id' => $userId,
            'token'   => $token,
        ]);
    }
}
```

Create `app/Decorators/StudentNotificationService/CachedStudentNotificationService.php`:

```php
<?php

namespace App\Decorators\StudentNotificationService;

use App\Interfaces\StudentInterfaces\StudentNotificationServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class CachedStudentNotificationService implements StudentNotificationServiceInterface
{
    public function __construct(private StudentNotificationServiceInterface $innerService) {}

    public function getNotifications(int $studentId): Collection
    {
        // Alerts are written by staff, not by anything on this service.
        return Cache::remember("student_notifications_{$studentId}", 3600,
            fn () => $this->innerService->getNotifications($studentId));
    }

    public function storeFcmToken(int $userId, string $token): void
    {
        // Nothing is stored, so there is no cached read to drop.
        $this->innerService->storeFcmToken($userId, $token);
    }
}
```

Create `app/Decorators/StudentNotificationService/LoggedStudentNotificationService.php`:

```php
<?php

namespace App\Decorators\StudentNotificationService;

use App\Interfaces\StudentInterfaces\StudentNotificationServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class LoggedStudentNotificationService implements StudentNotificationServiceInterface
{
    public function __construct(private StudentNotificationServiceInterface $innerService) {}

    public function getNotifications(int $studentId): Collection
    {
        $start = microtime(true);
        Log::info("[StudentNotificationService] Fetching notifications for Student ID: {$studentId}");

        try {
            $result = $this->innerService->getNotifications($studentId);
            $ms     = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentNotificationService] Fetched notifications for Student ID: {$studentId} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentNotificationService] FAILED for Student ID: {$studentId}. Error: " . $e->getMessage());
            throw $e;
        }
    }

    public function storeFcmToken(int $userId, string $token): void
    {
        Log::info("[StudentNotificationService] Storing FCM token for User ID: {$userId}");

        try {
            $this->innerService->storeFcmToken($userId, $token);
        } catch (\Exception $e) {
            Log::error("[StudentNotificationService] FAILED to store FCM token for User ID: {$userId}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Unit/Services/Student/StudentNotificationServiceTest.php`
Expected: PASS, 2 tests.

- [ ] **Step 5: Write the request, resource and controller**

Create `app/Http/Requests/Student/StoreFcmTokenRequest.php`:

```php
<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class StoreFcmTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['fcm_token' => 'required|string|max:512'];
    }
}
```

Create `app/Http/Resources/Student/StudentNotificationResource.php`:

```php
<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'category'    => 'Academic Updates',           // TODO: Calculate dynamically later
            'icon'        => 'edit_note',                  // TODO: Calculate dynamically later
            'title'       => 'Notification',               // TODO: Calculate dynamically later
            // student_alerts holds only the text and read_at; the human-friendly age
            // is computed rather than stored.
            'time'        => $this->created_at?->diffForHumans(),
            'description' => $this->alert,
            'read'        => $this->read_at !== null,
        ];
    }
}
```

Create `app/Http/Controllers/Api/Student/NotificationController.php`:

```php
<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\StoreFcmTokenRequest;
use App\Http\Resources\Student\StudentNotificationResource;
use App\Interfaces\StudentInterfaces\StudentNotificationServiceInterface;
use App\Traits\ResolvesStudentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    use ResolvesStudentContext;

    public function __construct(
        private readonly StudentNotificationServiceInterface $notificationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $student = $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Notifications retrieved successfully.',
            'data'    => [
                'notifications' => StudentNotificationResource::collection(
                    $this->notificationService->getNotifications($student->id)
                ),
            ],
        ], 200);
    }

    public function storeFcmToken(StoreFcmTokenRequest $request): JsonResponse
    {
        if (! $this->resolveStudent($request)) {
            return $this->notAStudentResponse();
        }

        $token = $request->validated()['fcm_token'];
        $this->notificationService->storeFcmToken($request->user()->id, $token);

        return response()->json([
            'status'  => true,
            'message' => 'FCM token send successfully.',
            'data'    => [
                'user_id'    => $request->user()->id,
                'fcm_token'  => $token,
                'updated_at' => now()->toIso8601ZuluString(),
            ],
        ], 200);
    }
}
```

- [ ] **Step 6: Register the binding and the routes**

`app/Providers/AppServiceProvider.php`:

```php
use App\Decorators\StudentNotificationService\CachedStudentNotificationService;
use App\Decorators\StudentNotificationService\LoggedStudentNotificationService;
use App\Interfaces\StudentInterfaces\StudentNotificationServiceInterface;
use App\Services\Student\StudentNotificationService;
```

```php
        $this->app->bind(StudentNotificationServiceInterface::class, function ($app) {
            return new LoggedStudentNotificationService(
                new CachedStudentNotificationService($app->make(StudentNotificationService::class))
            );
        });
```

`routes/api.php` — add `use App\Http\Controllers\Api\Student\NotificationController;` and, inside the `v1` group:

```php
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/fcm-token', [NotificationController::class, 'storeFcmToken']);
```

- [ ] **Step 7: Write the feature test**

Create `tests/Feature/Student/NotificationEndpointsTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use App\Models\Branch;
use App\Models\Student;
use App\Models\StudentAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_nested_and_carry_a_relative_time(): void
    {
        $user    = User::factory()->create();
        $student = Student::factory()->create(['user_id' => $user->id]);

        StudentAlert::withoutGlobalScopes()->create([
            'student_id' => $student->id, 'branch_id' => Branch::factory()->create()->id,
            'alert' => 'Your class starts in 5 minutes.', 'created_at' => now()->subMinutes(5),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.notifications')
            ->assertJsonPath('data.notifications.0.description', 'Your class starts in 5 minutes.')
            ->assertJsonPath('data.notifications.0.read', false)
            ->assertJsonStructure(['data' => ['notifications' => [['id', 'category', 'icon',
                                                                   'title', 'time',
                                                                   'description', 'read']]]]);
    }

    public function test_the_fcm_token_endpoint_echoes_the_documented_body(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/fcm-token', ['fcm_token' => 'dKx3v9mNqRt5sLw2'])
            ->assertOk()
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('data.fcm_token', 'dKx3v9mNqRt5sLw2');
    }

    public function test_the_fcm_token_is_required(): void
    {
        $user = User::factory()->create();
        Student::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/fcm-token', [])->assertStatus(422);
    }
}
```

- [ ] **Step 8: Run test to verify it passes**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/NotificationEndpointsTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 9: Commit**

```bash
./vendor/bin/pint app routes
git add app routes/api.php tests
git commit -m "feat(student): notification endpoints - alerts and FCM token

fcm-token has no column to write to, so the value is validated, logged and
echoed back. Documented in the spec."
```

---

### Task 13: End-to-end verification

All 21 endpoints exercised against a freshly seeded database, plus the whole suite.

**Files:**
- Create: `tests/Feature/Student/StudentRouteCoverageTest.php`
- Create: `docs/superpowers/plans/student-api-smoke.sh`

**Interfaces:**
- Consumes: everything from Tasks 1–12.
- Produces: nothing. This is the gate.

- [ ] **Step 1: Write the route-coverage test**

Create `tests/Feature/Student/StudentRouteCoverageTest.php`:

```php
<?php
namespace Tests\Feature\Student;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class StudentRouteCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** All 21 CDC endpoints exist, under v1, behind auth:sanctum. */
    public function test_every_student_route_is_registered_and_authenticated(): void
    {
        $expected = [
            'GET api/v1/courses', 'GET api/v1/faculty', 'GET api/v1/languages',
            'GET api/v1/working-hours', 'GET api/v1/courses/my-courses',
            'GET api/v1/my-course-details', 'GET api/v1/courses-completed',
            'POST api/v1/book-appointment', 'POST api/v1/renew-course',
            'GET api/v1/exams/questions', 'POST api/v1/exams/submit',
            'POST api/v1/international-exam-request', 'GET api/v1/booked-sessions',
            'GET api/v1/session-instructors', 'GET api/v1/instructor-schedule',
            'POST api/v1/book-session', 'GET api/v1/profile',
            'PUT api/v1/update-profile', 'GET api/v1/tools',
            'GET api/v1/notifications', 'POST api/v1/fcm-token',
        ];

        $registered = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $registered[$method . ' ' . $route->uri()] = $route->gatherMiddleware();
            }
        }

        foreach ($expected as $signature) {
            $this->assertArrayHasKey($signature, $registered, "{$signature} is not registered");
            $this->assertContains('auth:sanctum', $registered[$signature],
                "{$signature} is not behind auth:sanctum");
        }

        $this->assertCount(21, $expected);
    }
}
```

- [ ] **Step 2: Run it**

Run: `docker compose exec -T laravel.test php artisan test tests/Feature/Student/StudentRouteCoverageTest.php`
Expected: PASS, 1 test.

- [ ] **Step 3: Run the entire suite**

Run: `docker compose exec -T laravel.test php artisan test`
Expected: PASS. Then confirm CI's configuration also passes, since it runs on SQLite and excludes `@group future`:

```bash
docker compose exec -T -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: laravel.test php artisan test --exclude-group=future
```

- [ ] **Step 4: Seed a real database and capture a student token**

```bash
docker compose exec -T laravel.test php artisan migrate:fresh --seed
docker compose exec -T laravel.test php artisan tinker --execute="
\$student = \App\Models\Student::withoutGlobalScopes()->has('user')->first();
\$user = \$student->user;
\$user->forceFill(['password' => bcrypt('password'), 'is_active' => true])->save();
echo \$user->email . PHP_EOL;
echo \$user->createToken('smoke')->plainTextToken . PHP_EOL;
"
```

Expected: an email and a `1|xxxxx` token. Export it: `export TOKEN=<the token>`.

- [ ] **Step 5: Write and run the smoke script**

Create `docs/superpowers/plans/student-api-smoke.sh`:

```bash
#!/usr/bin/env bash
# Hits all 21 Student endpoints and prints the HTTP status of each.
# Usage: TOKEN=<sanctum token> COURSE_ID=1 TEACHER_ID=1 bash student-api-smoke.sh
set -u

BASE="${BASE:-http://localhost/api/v1}"
COURSE_ID="${COURSE_ID:-1}"
TEACHER_ID="${TEACHER_ID:-1}"
AUTH="Authorization: Bearer ${TOKEN}"
JSON="Content-Type: application/json"
ACCEPT="Accept: application/json"

hit () {  # hit <METHOD> <PATH> [BODY]
  local method="$1" path="$2" body="${3:-}"
  local code
  if [ -n "$body" ]; then
    code=$(curl -s -o /dev/null -w '%{http_code}' -X "$method" "$BASE$path" \
      -H "$AUTH" -H "$JSON" -H "$ACCEPT" -d "$body")
  else
    code=$(curl -s -o /dev/null -w '%{http_code}' -X "$method" "$BASE$path" \
      -H "$AUTH" -H "$ACCEPT")
  fi
  printf '%-6s %-42s %s\n' "$method" "$path" "$code"
}

hit GET  "/courses"
hit GET  "/faculty"
hit GET  "/languages"
hit GET  "/working-hours"
hit GET  "/courses/my-courses"
hit GET  "/my-course-details?course_id=${COURSE_ID}"
hit GET  "/courses-completed"
hit POST "/book-appointment" "{\"course_id\":${COURSE_ID}}"
hit POST "/renew-course?course_id=${COURSE_ID}"
hit GET  "/exams/questions?course_id=${COURSE_ID}"
hit POST "/exams/submit" "{\"exam_id\":1,\"answers\":[{\"question_id\":1,\"selected_option\":\"B\"}],\"time_taken_seconds\":1200}"
hit POST "/international-exam-request" "{\"course_id\":${COURSE_ID}}"
hit GET  "/booked-sessions"
hit GET  "/session-instructors?course_id=${COURSE_ID}"
hit GET  "/instructor-schedule?instructor_id=${TEACHER_ID}"
hit POST "/book-session" "{\"course_id\":${COURSE_ID},\"instructor_id\":${TEACHER_ID},\"date\":\"$(date -d '+3 days' +%F)\",\"time\":\"10:00\",\"session_type\":\"virtual\"}"
hit GET  "/profile"
hit POST "/update-profile" "{\"first_name\":\"Omar\",\"last_name\":\"Alhadi\",\"phone_number\":\"+963933123456\"}"
hit GET  "/tools"
hit GET  "/notifications"
hit POST "/fcm-token" "{\"fcm_token\":\"smoke-test-token\"}"
```

Run it. Pick a `COURSE_ID` the seeded student is actually enrolled in and a `TEACHER_ID` that teaches it:

```bash
docker compose exec -T laravel.test php artisan tinker --execute="
\$sc = \App\Models\StudentCourse::withoutGlobalScopes()->first();
echo 'COURSE_ID=' . \$sc->course_id . PHP_EOL;
echo 'TEACHER_ID=' . \App\Models\TeacherCourse::withoutGlobalScopes()->where('course_id', \$sc->course_id)->value('teacher_id') . PHP_EOL;
"
```

```bash
TOKEN=$TOKEN COURSE_ID=<id> TEACHER_ID=<id> bash "docs/superpowers/plans/student-api-smoke.sh"
```

Expected — every line 200 or 201, no 4xx and no 5xx:

```
GET    /courses                                   200
GET    /faculty                                   200
...
POST   /fcm-token                                 200
```

Anything else is a real failure: trace it, fix it, re-run. Note that `/book-appointment` returns 201 even on a repeat call, because enrolling is idempotent by design.

- [ ] **Step 6: Confirm the decorators are actually in the chain**

```bash
docker compose exec -T laravel.test php artisan tinker --execute="
foreach ([
  \App\Interfaces\StudentInterfaces\StudentCatalogServiceInterface::class,
  \App\Interfaces\StudentInterfaces\StudentCourseServiceInterface::class,
  \App\Interfaces\StudentInterfaces\StudentExamServiceInterface::class,
  \App\Interfaces\StudentInterfaces\StudentSessionServiceInterface::class,
  \App\Interfaces\StudentInterfaces\StudentProfileServiceInterface::class,
  \App\Interfaces\StudentInterfaces\StudentToolsServiceInterface::class,
  \App\Interfaces\StudentInterfaces\StudentNotificationServiceInterface::class,
] as \$i) { printf(\"%-62s %s\n\", class_basename(\$i), get_class(app(\$i))); }
"
```

Expected: every line resolves to a `Logged...` class. If any resolves to the base service, its binding is missing from `AppServiceProvider`.

- [ ] **Step 7: Verify the log trail**

```bash
docker compose exec -T laravel.test tail -40 storage/logs/laravel.log
```

Expected: `[StudentCatalogService]`, `[StudentCourseService]` … entries with millisecond timings from the smoke run — proof the logging decorators are wrapping the calls.

- [ ] **Step 8: Commit**

```bash
git add tests/Feature/Student/StudentRouteCoverageTest.php docs/superpowers/plans/student-api-smoke.sh
git commit -m "test: verify all 21 student routes are registered and reachable"
```

---

## Plan Self-Review

**Spec coverage.** Every section of `2026-08-10-student-role-api-design.md` maps to a task: §2 endpoints → Tasks 6–12 (all 21, asserted in Task 13 Step 1); §3 branch scoping → Task 2; §4 architecture, decorators and cache keys → Tasks 6–12; §5 data sourcing and stubs → the resources and services in Tasks 6–12; §6 model layer → Task 1; §7 requests and resources → Tasks 6–12; §8 seeders → Tasks 3–5; §9 testing → every task plus Task 13.

**Deviations from the spec, all deliberate:**

1. **No `InstructorScheduleResource`.** §7 listed one. `getInstructorSchedule` returns the finished array — slot generation is domain logic — so a resource would pass it through unchanged.
2. **`session-instructors` is not cached.** §4's key table did not list it either; Task 9 makes the omission explicit with a comment.
3. **Extra model work in Task 1** beyond §6: `Level` had no `$fillable`, `TeacherCourse`'s was commented out, `LevelFactory` did not exist, and `CourseFactory` had an unguarded `->first()->id`. All four block later tests.
4. **Extra seeder work in Task 3** beyond §8: `SessionsSeeder` existed but its loop body was empty, and `StudentCourseSeeder` never set `ended`, so `courses-completed` would always have returned an empty list.
5. **Cache version counters use `Cache::add()` before `Cache::increment()`.** The existing Admin decorators call `increment()` alone, which lands on 1 for a missing key — the same value the read default uses — so their very first write does not invalidate. The new decorators fix this; the Admin ones are left alone as out of scope.



