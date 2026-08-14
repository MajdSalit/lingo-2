# Student Role — Mobile/Web API

**Date:** 2026-08-10
**Scope:** Postman collection `Lingo App APIs` (frontend-authored CDC), 21 requests
**Status:** Approved design, ready for implementation planning

---

## 1. Context

The frontend teammate authored a consumer-driven contract for the Student role and exported it as a
Postman collection. It is the authoritative shape for these 21 endpoints. Nothing in the Student
surface exists in the backend yet.

Unlike the Admin work, this collection is **not** derived from an ERD — it was written against
finished UI screens. Roughly a third of every response body is presentation data (badge colours,
icons, flag emoji, hero images) that no table holds and no table should hold. Those fields are
stubbed, following the precedent already set by `FinanceService`.

**21 endpoints, 0 migrations, 7 services, 7 controllers, ~25 seeders covering 31 tables.**

### Decisions taken during design

| Decision | Choice |
|---|---|
| Response envelope | `{ status, message, data }` — the backend convention wins over the CDC's `success`. |
| Key casing | `snake_case` throughout, in both response bodies and request payloads. The CDC mixes `camelCase` and `snake_case`; we normalise. |
| Route naming | Cleaned: kebab-case, `v1` prefix, CDC typos (`Book _appointment`, `renew_ course`, `course_ id`) dropped. |
| Authentication | Every route inside the existing `Route::middleware('auth:sanctum')` group. No new middleware. |
| Authorization | `auth:sanctum` only, matching the Admin decision. No role gating. |
| Migrations | **None.** Migrations are the absolute source of truth; models bend to them, never the reverse. |
| Branch scoping | Derived from `student_course.branch_id`. See §3. |
| Missing data | Stubbed with `// TODO: Calculate dynamically later`. |
| `correct_answer` | Returned with the questions, as the CDC documents — the client reveals it after the student answers. |
| Service style | Admin style: one interface per domain, several methods, `Logged(Cached(Base))`. |
| Verification | Seed, hit all 21 endpoints, and ship unit tests runnable via `php artisan test`. |

---

## 2. Endpoints

All routes live inside the existing `Route::middleware('auth:sanctum')` group in `routes/api.php`.

| # | Method | Route | Controller | Status |
|---|---|---|---|---|
| 1 | GET | `/api/v1/courses` | `CatalogController@featuredCourses` | 200 |
| 2 | GET | `/api/v1/faculty` | `CatalogController@faculty` | 200 |
| 3 | GET | `/api/v1/languages` | `CatalogController@languages` | 200 |
| 4 | GET | `/api/v1/working-hours` | `CatalogController@workingHours` | 200 |
| 5 | GET | `/api/v1/courses/my-courses` | `CourseController@myCourses` | 200 |
| 6 | GET | `/api/v1/my-course-details?course_id=` | `CourseController@details` | 200 |
| 7 | GET | `/api/v1/courses-completed` | `CourseController@completed` | 200 |
| 8 | POST | `/api/v1/book-appointment` | `CourseController@bookAppointment` | 201 |
| 9 | POST | `/api/v1/renew-course?course_id=` | `CourseController@renew` | 201 |
| 10 | GET | `/api/v1/exams/questions?course_id=` | `ExamController@questions` | 200 |
| 11 | POST | `/api/v1/exams/submit` | `ExamController@submit` | 200 |
| 12 | POST | `/api/v1/international-exam-request` | `ExamController@internationalRequest` | 201 |
| 13 | GET | `/api/v1/booked-sessions` | `SessionController@booked` | 200 |
| 14 | GET | `/api/v1/session-instructors?course_id=` | `SessionController@instructors` | 200 |
| 15 | GET | `/api/v1/instructor-schedule?instructor_id=` | `SessionController@instructorSchedule` | 200 |
| 16 | POST | `/api/v1/book-session` | `SessionController@book` | 201 |
| 17 | GET | `/api/v1/profile` | `ProfileController@show` | 200 |
| 18 | PUT\|POST | `/api/v1/update-profile` | `ProfileController@update` | 200 |
| 19 | GET | `/api/v1/tools` | `ToolsController@index` | 200 |
| 20 | GET | `/api/v1/notifications` | `NotificationController@index` | 200 |
| 21 | POST | `/api/v1/fcm-token` | `NotificationController@storeFcmToken` | 200 |

**Route naming.** The CDC's paths carry literal typos — `Book _appointment`, `renew_ course`,
and the query key `course_ id` all contain an embedded space, which percent-encodes to `%20` and
would force the frontend to build URLs by hand. `MyCourseDetails` is PascalCase; the prefix
alternates between `/api/v1/` and `/api/`. All of it is normalised to kebab-case under `v1`.
The frontend collection needs updating to match — this is the one place we deliberately diverge
from the CDC's literal text.

**`update-profile` accepts both `PUT` and `POST`.** The CDC specifies `PUT` with a multipart body,
but PHP does not populate `$_FILES` for `PUT` requests, so the avatar upload only works over `POST`.
Registering both verbs lets the documented call succeed for the text fields and the avatar upload
succeed over `POST`, without a second endpoint.

**Creates return 201.** `book-appointment`, `renew-course`, `international-exam-request` and
`book-session` all insert a row. The CDC shows 200 for each; 201 is correct and the body is
unchanged, so the frontend's success check (`status === true`) is unaffected.

**Request payloads are snake_case too.** The CDC posts `questionId` / `selectedOption` to
`exams/submit`; we accept `question_id` / `selected_option`. Query keys likewise: `course_id`
(the CDC sends `id_course` as form data on a GET for `exams/questions`, and `course_ id` with a
space for `my-course-details`). The frontend collection needs the same update as the paths.

---

## 3. Branch scoping

`BelongsToBranch` filters on the authenticated user's `employee.branch_id`. **A student has no
employee row**, so for every student request the trait finds no employee, applies no `where`, and
silently returns *every branch's* rows. `users` and `students` both lack a `branch_id` column, and
no migration may be added, so the branch must come from data that already exists.

**Resolution:** the student's most recent `student_course` row carries `branch_id`.

```
$request->user()->student  →  latest student_course (unscoped)  →  branch_id
```

This lives in `app/Traits/ResolvesStudentContext.php`, used by all seven student controllers, and
mirrors the shape of `InstituteController::branchId()`:

```php
protected function studentContext(Request $request): ?array   // ['student' => Student, 'branchId' => ?int]
protected function notAStudentResponse(): JsonResponse         // 403 "Your account is not a student account."
```

Because the global scope cannot be relied on, **every student service filters `branch_id`
explicitly** rather than trusting the trait. The trait stays on every model whose table actually has
the column, for the Admin surface's benefit (see §6 for the one model where it is removed).

**Students with no enrolment.** A newly created student has no `student_course` row and therefore no
branch. They must still be able to browse before they enrol, so:

- Catalogue reads (`courses`, `faculty`, `languages`, `working-hours`) fall back to institute-wide —
  no branch filter, all branches' rows.
- Personal reads (`my-courses`, `booked-sessions`, `notifications`, `tools`, `courses-completed`)
  return an empty collection.
- Writes that require a branch (`book-session`, `renew-course`, `international-exam-request`)
  answer **422** with `"You are not enrolled in any course yet."`
- `book-appointment` is the enrolment endpoint itself and takes the branch from the target course.

A user with no `student` row at all gets **403** from every route in this surface.

---

## 4. Architecture

Controller → FormRequest → Interface → Service → Resource, exactly as the Admin surface. Controllers
never touch Eloquent.

| Interface (`app/Interfaces/StudentInterfaces/`) | Service (`app/Services/Student/`) | Controller (`app/Http/Controllers/Api/Student/`) | Endpoints |
|---|---|---|---|
| `StudentCatalogServiceInterface` | `StudentCatalogService` | `CatalogController` | 1–4 |
| `StudentCourseServiceInterface` | `StudentCourseService` | `CourseController` | 5–9 |
| `StudentExamServiceInterface` | `StudentExamService` | `ExamController` | 10–12 |
| `StudentSessionServiceInterface` | `StudentSessionService` | `SessionController` | 13–16 |
| `StudentProfileServiceInterface` | `StudentProfileService` | `ProfileController` | 17–18 |
| `StudentToolsServiceInterface` | `StudentToolsService` | `ToolsController` | 19 |
| `StudentNotificationServiceInterface` | `StudentNotificationService` | `NotificationController` | 20–21 |

Controllers sit in the `Api\Student\` sub-namespace because `Api\StudentController` is already the
Admin student-management controller.

**Working hours reuses the Admin service.** `WorkingHoursServiceInterface::getWorkingHours($branchId)`
already exists, already returns `operating_hours` rows, and is already decorated and cached under
`working_hours_{branchId}`. `CatalogController` injects it and shapes the output with a new
`StudentWorkingHoursResource`. Duplicating it into `Student/` would mean two caches of the same rows
invalidating independently.

### Decorator pipeline

Every one of the seven services is bound in `AppServiceProvider::register()` as
`Logged(Cached(Base))`, following `app/Decorators/<ServiceName>/`:

```php
$this->app->bind(StudentCatalogServiceInterface::class, function ($app) {
    return new LoggedStudentCatalogService(
        new CachedStudentCatalogService($app->make(StudentCatalogService::class))
    );
});
```

Fourteen decorator classes under `app/Decorators/StudentCatalogService/`,
`app/Decorators/StudentCourseService/`, and so on. Write methods pass through the cached layer to
perform invalidation, exactly as `CachedInstituteService::updateInstituteInformation` does.

### Cache keys

TTL 3600 throughout, flat string keys, no Redis tags — the two documented shapes:

| Key | Shape | Invalidated by |
|---|---|---|
| `student_languages` | Institute-wide list | — (read-only) |
| `student_featured_courses_{branchId}` | Branch catalogue | — (read-only) |
| `student_faculty_{branchId}` | Branch catalogue | — (read-only) |
| `student_profile_{userId}` | Single object | `Cache::forget` on update-profile |
| `student_tools_{studentId}` | Single object | — (read-only) |
| `student_my_courses_v{n}_{studentId}` | Versioned list | `Cache::increment` on enrol, renew |
| `student_completed_courses_v{n}_{studentId}` | Versioned list | `Cache::increment` on enrol, renew |
| `student_course_details_v{n}_{studentId}_{courseId}` | Versioned object | `Cache::increment` on enrol, renew |
| `student_booked_sessions_v{n}_{studentId}` | Versioned list | `Cache::increment` on book-session |
| `student_instructor_schedule_v{n}_{instructorId}` | Versioned list | `Cache::increment` on book-session |
| `student_notifications_{studentId}` | Single object | — (read-only) |
| `student_exam_questions_{courseId}` | Single object | — (read-only) |

The version counters are `student_my_courses_version_{studentId}` and friends, incremented so every
cached page for that student is orphaned at once. Nothing here is paginated — the CDC returns bare
arrays — so the `_page_{p}_{perPage}` component of the Admin list keys does not apply.

`session-instructors`, `submit`, `international-exam-request` and `fcm-token` are not cached:
the first is a two-row lookup, the rest are writes.

---

## 5. Data sourcing

### Backed by real tables

| Endpoint | Source |
|---|---|
| `courses` | `courses` + `teacher_courses` → `teachers` → `employees` → `users` |
| `faculty` | `teachers` → `employees` → `users`; `languages` via `teacher_courses` → `courses` |
| `languages` | `languages` (`name`, `courses_number`) |
| `working-hours` | `operating_hours` via the Admin `WorkingHoursService` |
| `my-courses` | `student_course` + `courses`; `progress` = `total_attended_sessions / session_count` |
| `my-course-details` | `student_session_reservations` (attendance) + `library_files` (documents/audio) |
| `courses-completed` | `student_course` where `ended = true` |
| `book-appointment` | inserts `student_course` |
| `renew-course` | inserts `course_session_renew_requests` |
| `exams/questions` | `quiz_questions` + `quiz_question_answers` |
| `international-exam-request` | inserts `student_international_exam_requests` |
| `booked-sessions` | `student_session_reservations` → `lesson_plans` → `teachers` |
| `session-instructors` | `teacher_courses` → `teachers` → `employees` → `users` |
| `instructor-schedule` | `teacher_work_hour_schedules`, minus booked `student_session_reservations`, minus `holidays` |
| `book-session` | inserts `student_session_reservations` (resolving `lesson_plan_id` from teacher + date) |
| `profile` | `users` + `student_certificate_requests`; `courses_completed` = count of ended enrolments |
| `update-profile` | `users` + `FileStorageService` for the avatar |
| `tools` | `student_session_summaries` → `class_summaries` |
| `notifications` | `student_alerts` |

### Stubbed

Every stub carries `// TODO: Calculate dynamically later` beside it.

| Field | Endpoint(s) | Why |
|---|---|---|
| `badge`, `color`, `image` | courses | Presentation only; no column |
| `level` as a string (`"B2-C1"`) | courses | `levels.name` is a single level, not a range |
| `duration` (`"12 Weeks"`), `sessions` (`"10 Sessions"`) | courses | Formatted from the integer columns |
| `role`, `image` on instructors | courses, faculty | `employees.job_title` is free text; no avatar per teacher |
| `bio`, `bg_color` | faculty | No column |
| `flag` | languages | No column; a static name→emoji map |
| `level_color`, `image`, `schedule` | my-courses | No column; `schedule` needs a recurring-slot model that doesn't exist |
| `icon`, `color` | my-course-details library | Derived from `file_type` |
| `follow_up` | my-course-details | No column |
| `exam_id`, `exam_title`, `total_questions` | exams/questions | No `exams` table — quiz questions hang off a course |
| `category`, `quote` | exams/questions | No column on `quiz_questions` |
| `grade` | courses-completed | No column on `student_course` |
| `zoom_link`, `location` | booked-sessions, book-session | No column on `student_session_reservations` |
| `active_flashcard` (entire block) | tools | No flashcard table exists anywhere |
| `level`, certificate `date` formatting | profile | No level column on `students` |
| `category`, `icon`, relative `time` | notifications | `student_alerts` holds only `alert` text + `read_at` |

### Not persisted at all

- **`POST /exams/submit`** — no attempts or answers table exists. The endpoint validates the payload
  (`exam_id`, `answers[].question_id`, `answers[].selected_option`, `time_taken_seconds`), logs it,
  and returns the CDC's bare success body. Scoring is impossible without somewhere to write.
- **`POST /fcm-token`** — `users` has no `fcm_token` column. The endpoint validates the token and
  echoes the CDC's response body (`user_id`, `fcm_token`, `updated_at`) without writing.

Both are marked `// TODO: Calculate dynamically later` and both are the first things to revisit when
a migration is allowed.

### `correct_answer`

Returned alongside the options, as the CDC documents, so the client can reveal the answer the moment
the student commits. The answer key therefore reaches the device before the student answers, and any
student can read it from the network tab. Accepted deliberately; noted here so it is not mistaken
for an oversight.

---

## 6. Model layer

Migrations are never edited. Where a model and its migration disagree, **the model changes.**

### File renames (PSR-4)

Three model files declare a class whose name does not match the filename, so
`composer`'s `App\ => app/` PSR-4 mapping cannot autoload them. Verified in the container:
`App\Models\ReservationFine`, `App\Models\TeacherSessionPrice` and `App\Models\TeacherWorkHourSchedule`
all resolve to *not found*. `TeacherWorkHourSchedule` is what `instructor-schedule` reads, so this
blocks the work.

| From | To |
|---|---|
| `app/Models/ReservationsFine.php` | `app/Models/ReservationFine.php` |
| `app/Models/TeachersSessionsPrice.php` | `app/Models/TeacherSessionPrice.php` |
| `app/Models/TeachersWorkHoursSchedule.php` | `app/Models/TeacherWorkHourSchedule.php` |

Contents are unchanged. The class names inside are already correct, and each already resolves to the
right table by Laravel's convention (`reservation_fines`, `teacher_session_prices`,
`teacher_work_hour_schedules`).

### `Teacher` — remove the trait

`teachers` has columns `id`, `employee_id`, `deleted_at`, `created_at`, `updated_at`. It has **no
`branch_id`**, yet the model declares `use BelongsToBranch` and lists `branch_id` in `$fillable`.
Any authenticated query on `Teacher` emits `where teachers.branch_id = ?` and fails at the database.
Seeders and tests never caught it because neither runs with an authenticated user.

Both the trait and the `branch_id` fillable entry are removed. Teacher scoping continues to work
through `teacher_courses.branch_id`, which is a real column and already carries the trait.

### Add the trait where the column exists

Per the standing rule — a model whose table has a `branch_id` foreign key must carry
`BelongsToBranch` and `branch_id` in `$fillable`:

| Model | Change |
|---|---|
| `Announcement` | add trait (fillable already correct) |
| `LibraryFile` | add trait (fillable already correct) |
| `libraryDirectory` | add trait (fillable already correct) |
| `MonthlyTeacherQuota` | add trait (fillable already correct) |
| `Holiday` | add trait + `branch_id` to `$fillable` |
| `StudentCourse` | add trait + a `$fillable` (the pivot has none today) |

⚠️ **`holidays.branch_id` and `announcements.branch_id` are nullable** — that is how institute-wide
rows are represented. `where branch_id = X` excludes `NULL`, so adding the trait hides global
holidays and global announcements from every branch-scoped query. The trait is added as specified,
and `instructor-schedule` — the one student endpoint that reads holidays — calls
`withoutGlobalScopes()` with a comment explaining why. Any future consumer of these two tables must
do the same or lose the global rows.

### Other model corrections

| Model | Change |
|---|---|
| `Course` | `$fillable` → `course_name`, `branch_id`, `language_id`, `level_id`, `description`, `price_in_dollar`, `price_in_new_syp`, `duration`, `session_count`, `contract`. Drop `$casts['level' => CourseLevel::class]` — `level` is not a column; `level_id` is a foreign key. |
| `StudentSessionReservation` | Drop `teacher_id` from `$fillable` — no such column. Add casts for `session_date`, `dual_session`, `is_fixed`. |
| `Student` | Remove the dead `BelongsToBranch` import (imported, never used; `students` has no `branch_id`). |

`CourseSeeder`, `CourseFactory` and `CourseService` are re-checked against the corrected `Course`
fillable as part of the change.

### Relations to add

`Student::alerts()`, `Student::certificateRequests()`, `Student::internationalExamRequests()`,
`Student::studentCourses()` (hasMany on the pivot, needed for branch resolution),
`User::preference()`, `Course::quizQuestions()`, `Course::sessionRenewRequests()`,
`StudentCourse::reservations()`, `StudentCourse::certificateRequests()`,
`StudentSessionReservation::studentCourse()`, `StudentSessionReservation::summary()`,
`QuizQuestion::answers()` (exists), `TeacherWorkHourSchedule::teacher()` (exists).

---

## 7. Requests and Resources

New `FormRequest` classes in `app/Http/Requests/` follow the existing convention — `authorize()`
returns `true`, validation only:

`BookAppointmentRequest`, `RenewCourseRequest`, `SubmitExamAnswersRequest`,
`InternationalExamRequestRequest`, `BookSessionRequest`, `UpdateStudentProfileRequest`,
`StoreFcmTokenRequest`, `GetExamQuestionsRequest`, `GetCourseDetailsRequest`,
`GetSessionInstructorsRequest`, `GetInstructorScheduleRequest`.

New `JsonResource` classes in `app/Http/Resources/` — one per contract shape, snake_case keys:

`FeaturedCourseResource`, `FacultyMemberResource`, `StudentLanguageResource`,
`StudentWorkingHoursResource`, `EnrolledCourseResource`, `CourseAttendanceResource`,
`CourseLibraryFileResource`, `CompletedCourseResource`, `ExamQuestionResource`,
`BookedSessionResource`, `SessionInstructorResource`, `InstructorScheduleResource`,
`StudentProfileResource`, `StudentCertificateResource`, `ClassSummaryResource`,
`StudentNotificationResource`.

Existing resources are reused where the shape matches; none of the Admin resources do, because they
are all camelCase and shaped for different screens.

---

## 8. Seeders and factories

31 tables currently have neither a seeder nor a factory. All of them get covered, in ~25 seeders
(some tables pair naturally — quiz questions with their answers, about-us sections with their
multimedia) plus factories for the tables the student endpoints read.

**Student-facing, needed for the endpoints to return data:**
`quiz_questions`, `quiz_question_answers`, `student_alerts`, `student_session_summaries`,
`student_certificate_requests`, `course_session_renew_requests`,
`student_international_exam_requests`, `teacher_courses`, `teacher_work_hour_schedules`,
`holidays`, `user_preferences`, `final_exam_appointments`.

**Finance and operations:**
`employee_payrolls`, `teacher_payrolls`, `employee_ledgers`, `main_treasuries`,
`main_treasury_logs`, `commission_rules`, `employee_commission_rule`, `reservation_fines`,
`monthly_teacher_quotas`, `teacher_session_prices`, `complaints`, `institute_statistics_reports`.

**Content and admin:**
`announcements`, `announcments_multimedia`, `about_us_sections`, `about_us_section_multimedia`,
`admin_student_notes`, `student_blacklists`, `manager_appointments`.

All are appended to `DatabaseSeeder::run()` in dependency order, after the existing chain. Seeders
use fixed, readable data rather than pure Faker noise where the student endpoints read them, so the
contract examples are recognisable in the responses.

**SQLite compatibility.** CI runs on SQLite; no seeder may use MySQL-only SQL.

---

## 9. Testing

**Unit tests** (`tests/Unit/Services/Student/`) — one per service, mocking Eloquent through seeded
data, matching the style of `tests/Unit/Services/LibraryFileServiceTest.php`.

**Decorator tests** (`tests/Unit/Decorators/`) — one per cached decorator, asserting the key is
written on read and dropped/incremented on write, matching `CachedInstituteServiceTest.php`.

**Feature tests** (`tests/Feature/Student/`) — one per endpoint: happy path, the 403 for a
non-student, and the empty/422 path for a student with no enrolment.

All runnable with `php artisan test`, and SQLite-safe so CI is unaffected.

**Manual verification.** `migrate:fresh --seed` against the Docker stack, log in as a seeded
student, and call all 21 endpoints, capturing the real responses.

---

## 10. Out of scope

- Any migration. Two endpoints (`exams/submit`, `fcm-token`) are inert as a direct result.
- Role or permission enforcement — a student token can currently call the Admin routes, unchanged
  from today's behaviour.
- Rate limiting beyond the existing `api` limiter.
- Push delivery itself (FCM send), notification read/dismiss endpoints, and pagination — none are
  in the CDC.
- The `Course` fillable correction may surface latent breakage in Admin code paths that relied on
  mass-assigning non-existent attributes; those are fixed if the test suite catches them, not
  hunted for proactively.
