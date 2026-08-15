<?php

namespace App\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\BatchStatus;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\CourseBatchServiceInterface;
use App\Models\Course;
use App\Models\CourseBatch;
use App\Models\CourseBatchSession;
use App\Models\Holiday;
use App\Models\LessonPlan;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * The course list with its occupancy, the cohort (شعبة) generator, and the still-stubbed
 * contract PDF.
 *
 * Two rules govern this class.
 *
 * 1. GENERATION IS THE WORK. The contract's success message is
 *    تم توليد جدول الجلسات بنجاح — "the session schedule was generated successfully" — so
 *    createBatch() is not an insert with a timetable hanging off it. A cohort whose
 *    schedule cannot be placed must not exist, which is why every step of spec §4.2 sits
 *    inside one transaction.
 *
 * 2. THE BRANCH IS AN ARGUMENT, NEVER A GLOBAL SCOPE. CourseBatch and CourseBatchSession
 *    deliberately do not use BelongsToBranch (Phase 2 §2.2), and Course's copy of it is
 *    inert whenever nobody is authenticated — a console call or a unit test would read
 *    every branch in the institute and never notice. Every predicate here is written by
 *    hand against the branch that was passed in.
 */
class CourseBatchService implements CourseBatchServiceInterface
{
    /**
     * The longest cohort this endpoint will place.
     *
     * `total_sessions` is an unsignedSmallInteger, so the column itself would take 65,535
     * — and the generator walks a day at a time, so that is millions of iterations and
     * 131,000 rows from one request. 365 is past any real course (three sessions a week
     * for two years is 312) and keeps the worst case bounded. The FormRequest repeats the
     * bound; this one covers the direct service call.
     */
    private const MAX_SESSIONS = 365;

    /**
     * How far the generator may walk per session before giving up: seven weeks each.
     *
     * A schedule of one weekday needs seven days per session, so this leaves room for six
     * consecutive weeks of holidays on that weekday. Past that the request is not a
     * schedule that runs long, it is a schedule that does not terminate — and a loop with
     * no bound in a request handler is an outage.
     */
    private const DAYS_PER_SESSION = 49;

    public function __construct(
        // Defaulted to the class the container injects anyway, so a hand-built instance
        // in a unit test keeps working unchanged; a class-typed parameter is still
        // resolved through make() when the binding builds this service.
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function courses(int $branchId): array
    {
        $courses = Course::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->with(['language', 'level'])
            // The cohort count comes off the relation, so a soft-deleted batch stops
            // being counted the moment it is cancelled.
            ->withCount('batches')
            ->orderBy('id')
            ->get();

        $enrolled = $this->enrolmentCounts($courses->modelKeys());

        foreach ($courses as $course) {
            // Nullable in the column and it must stay distinguishable from 0: a course
            // nobody has sized is a real state, not a course with no seats.
            $capacity = $course->capacity === null ? null : (int) $course->capacity;
            $count = (int) ($enrolled[$course->id] ?? 0);

            $course->setAttribute('enrolled', $count);
            // null, never 0.0, when there is no denominator — spec §2.2. The resource
            // passes it through as null so the frontend can print "—" rather than a 0%
            // that reads as an empty classroom.
            $course->setAttribute(
                'occupancy_rate',
                $capacity > 0 ? round($count / $capacity * 100, 2) : null
            );
        }

        // Sized courses only, in both figures. Averaging the per-course rates rather than
        // dividing total enrolled by total capacity is what spec §2.2 asks for — it
        // "excludes a course from the average", which is a statement about a mean of
        // rates, and it stops one 200-seat course from drowning out ten small ones.
        $sized = $courses->filter(fn (Course $course) => (int) $course->capacity > 0);

        return [
            'stats' => [
                'total_courses' => $courses->count(),
                // Reported rather than left implicit: an average over 3 of 90 courses is
                // a different number from an average over 90, and the reader cannot tell
                // which they are looking at without this.
                'sized_courses' => $sized->count(),
                // Derived from the same rows the response lists, not from a second SUM()
                // query — two numbers computed two ways are two numbers free to disagree,
                // and the list is the one the accountant is looking at.
                'total_enrolled' => (int) $courses->sum(fn (Course $course) => (int) $course->enrolled),
                'average_occupancy_rate' => $sized->isEmpty()
                    ? 0.0
                    : round((float) $sized->avg(fn (Course $course) => (float) $course->occupancy_rate), 2),
                // SUM(capacity × price) over the branch's live courses: what the institute
                // would take at full occupancy, which is what "expected" means against a
                // capacity figure (spec §2.2). Course soft-deletes, so a retired course is
                // already out of $courses and out of this.
                'total_expected_revenue_syp_new' => (float) $sized->sum(
                    fn (Course $course) => (int) $course->capacity * (float) $course->price_in_new_syp
                ),
            ],
            'courses' => $courses,
        ];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function createBatch(array $data, int $branchId, int $employeeId): CourseBatch
    {
        // Spec §4.1: a cohort is opened at your own branch. Checked before anything is
        // resolved, so a foreign branchId cannot even probe another branch's catalogue.
        if (isset($data['branchId']) && (int) $data['branchId'] !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only open a batch at your own branch.'
            );
        }

        // Spec §4.2, all five steps in ONE transaction: a cohort whose timetable cannot be
        // written must not exist, and half a timetable is worse than none — the batch
        // would read as a running course with sessions silently missing from the middle.
        //
        // Note that a MISSING wrapper here would pass every test in the suite:
        // RefreshDatabase already holds a transaction, so a rollback appears to work
        // whether or not this line exists. It is written from the call site for that
        // reason, not because a red test demanded it.
        return DB::transaction(function () use ($data, $branchId, $employeeId) {
            $course = $this->resolveCourse($data, $branchId);
            $teacher = $this->resolveInstructor($data);

            $days = $this->scheduleDays($data['scheduleDays'] ?? []);
            $total = $this->sessionCount($data['totalSessions'] ?? 0);
            $maxCapacity = $this->maxCapacity($data['maxCapacity'] ?? 0);

            // Computed before the insert although §4.2 numbers it after: it is a pure
            // function of the body and the holiday table, writes nothing, and failing
            // here means no row was ever created to roll back.
            $dates = $this->sessionDates(
                $this->startDate($data['startDate'] ?? null),
                $days,
                $total,
                $this->holidayRanges($branchId)
            );

            $batch = CourseBatch::create([
                // `code` is unique and NOT NULL but its real value is derived from the row
                // id, which does not exist until the insert has run. Rewritten two lines
                // down, inside the same transaction, so the placeholder is never visible.
                'code' => 'BATCH-'.Str::uuid(),
                'course_id' => $course->id,
                'branch_id' => $branchId,
                'teacher_id' => $teacher->id,
                'instructor_name' => $this->instructorLabel($data, $teacher),
                // The FIRST GENERATED SESSION, not the date the caller typed. Ask for a
                // Friday start on a Sun/Tue schedule and the cohort starts on the Sunday;
                // storing the Friday would put a start date on the row that no session
                // ever falls on. The seeder stores it the same way.
                'start_date' => $dates[0],
                'schedule_days' => $days['codes'],
                'total_sessions' => $total,
                'max_capacity' => $maxCapacity,
                'status' => BatchStatus::ACTIVE->value,
                'created_by' => $employeeId,
            ]);

            $batch->update(['code' => 'BATCH-'.$batch->id]);

            $this->writeTimetable($batch, (int) $teacher->id, $dates);

            // Last inside the transaction, so a generation that rolls back leaves no line
            // claiming a cohort was opened. Scalars and already-loaded attributes only:
            // record()'s catch(\Throwable) runs INSIDE the method, and these arguments are
            // evaluated before it is entered — anything here that could throw or query
            // would take the whole transaction down with it.
            $this->audit->record(
                AuditAction::CREATE_BATCH->value,
                'CourseBatches',
                (string) $batch->id,
                [
                    'branch_id' => $branchId,
                    'course_id' => (int) $course->id,
                    'teacher_id' => (int) $teacher->id,
                    'schedule_days' => implode(',', $days['codes']),
                    'total_sessions' => $total,
                    'max_capacity' => $maxCapacity,
                    'first_session_date' => $dates[0],
                    'last_session_date' => $dates[count($dates) - 1],
                ],
            );

            return $this->withContext($batch);
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function contractPdf(int $courseId): array
    {
        // Cross-branch on purpose: §4.1's table fences GET /courses to the caller's branch
        // and says nothing about this one, the same treatment the shipping board gets.
        // findOrFail rather than trusting the id — handing back a download URL for a
        // course that does not exist is a 200 nobody can act on.
        $course = Course::withoutGlobalScope('branch')->findOrFail($courseId);

        // ===================================================================
        // STUBBED: nothing renders a file yet.
        // TO-DO: rewire once barryvdh/laravel-dompdf (PDF) is in composer.json. Nothing
        // renders a file today, so the URL points at a path that will exist once
        // generation is implemented. courses.contract already holds the text.
        // ===================================================================
        $name = 'course_contract_'.$course->id.'_'.now()->format('Ymd').'.pdf';

        return [
            'download_url' => "/temp/downloads/{$name}",
            'file_name' => $name,
            'expires_at' => now()->addHours(3)->toIso8601String(),
        ];
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * Live enrolments per course, in one grouped query rather than one per row.
     *
     * "Live" is `withdrawn_at IS NULL`, which is FinancialReportService::enrolments()'s
     * definition verbatim. A second definition of what counts as enrolled would put this
     * screen's occupancy permanently out of step with the receivables report.
     *
     * @param  array<int, int|string>  $courseIds
     * @return Collection<int, int>
     */
    private function enrolmentCounts(array $courseIds): Collection
    {
        if ($courseIds === []) {
            return collect();
        }

        return StudentCourse::withoutGlobalScope('branch')
            ->whereIn('course_id', $courseIds)
            ->whereNull('withdrawn_at')
            ->groupBy('course_id')
            // COUNT(*) with course_id in the GROUP BY: standard SQL, and it survives
            // MySQL's ONLY_FULL_GROUP_BY as well as SQLite.
            ->selectRaw('course_id, COUNT(*) as total')
            ->pluck('total', 'course_id');
    }

    /**
     * The course this cohort runs, by id or by name.
     *
     * Spec §4.2 says "id or code", and `courses` has NO `code` column — `course_name` is
     * the only textual handle the table offers, so that is what the fallback matches.
     * A digits-only reference is tried as an id first and then as a name, exactly as
     * InventoryItem::resolve() does, so a course literally named "101" still resolves.
     *
     * Narrowed to the caller's branch: a Damascus cohort running an Aleppo course is not
     * a thing, and resolving across branches would confirm another branch's catalogue to
     * somebody who cannot read it.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCourse(array $data, int $branchId): Course
    {
        $ref = $data['courseId'] ?? null;

        if (! is_scalar($ref) || (string) $ref === '') {
            throw ValidationException::withMessages([
                'courseId' => 'Name the course by its id or by its name.',
            ]);
        }

        $scoped = fn () => Course::withoutGlobalScope('branch')->where('branch_id', $branchId);
        $course = null;

        if (is_int($ref) || ctype_digit((string) $ref)) {
            $course = $scoped()->find((int) $ref);
        }

        $course ??= $scoped()->where('course_name', (string) $ref)->first();

        if (! $course) {
            throw ValidationException::withMessages([
                'courseId' => "No course matches \"{$ref}\" at your branch.",
            ]);
        }

        return $course;
    }

    /**
     * The instructor, by `instructorId` or by `instructorName` (spec §4.2 step 1).
     *
     * The name search is deliberately not a `CONCAT(...) = ?`: `users` has no name column,
     * and CONCAT is not portable to the SQLite CI runs on. Instead every whitespace token
     * of the typed name must appear in one of the three name columns, and the assembled
     * name is compared in PHP afterwards so an exact match beats a partial one.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveInstructor(array $data): Teacher
    {
        $id = $data['instructorId'] ?? null;

        if (is_scalar($id) && (string) $id !== '') {
            $teacher = $this->instructorQuery()->find((int) $id);

            if (! $teacher) {
                throw ValidationException::withMessages([
                    'instructorId' => "No instructor matches \"{$id}\".",
                ]);
            }

            return $teacher;
        }

        $name = $this->typedInstructorName($data);

        if ($name === '') {
            // 422 rather than a silent default: a cohort with no instructor is not a
            // cohort, and picking one for the caller would book somebody's week for them.
            throw ValidationException::withMessages([
                'instructorId' => 'Name the instructor by instructorId or by instructorName.',
            ]);
        }

        $tokens = preg_split('/\s+/u', $name) ?: [];

        $candidates = $this->instructorQuery()
            ->whereHas('employee', fn ($query) => $query
                // Employee carries BelongsToBranch. Left on, its scope would narrow the
                // search to the caller's branch under HTTP and to every branch from a
                // console call — two different answers to one question. Instructors are
                // not branch-scoped in this schema (`teachers` has no branch_id at all),
                // so the honest search is the unscoped one.
                ->withoutGlobalScope('branch')
                ->whereHas('user', function ($user) use ($tokens) {
                    foreach ($tokens as $token) {
                        $user->where(fn ($part) => $part
                            ->where('first_name', 'like', '%'.$token.'%')
                            ->orWhere('middle_name', 'like', '%'.$token.'%')
                            ->orWhere('last_name', 'like', '%'.$token.'%'));
                    }
                }))
            ->orderBy('id')
            ->get();

        $teacher = $candidates->first(fn (Teacher $t) => $this->assembledName($t) === $name)
            ?? $candidates->first();

        if (! $teacher) {
            throw ValidationException::withMessages([
                'instructorName' => "No instructor matches \"{$name}\".",
            ]);
        }

        return $teacher;
    }

    /**
     * Teachers with the identity behind them, and the branch scope taken off the employee
     * so a lazy read later cannot silently null the user out.
     */
    private function instructorQuery(): Builder
    {
        return Teacher::with([
            'employee' => fn ($query) => $query->withoutGlobalScope('branch')->with('user'),
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function typedInstructorName(array $data): string
    {
        $name = $data['instructorName'] ?? null;

        return is_scalar($name) ? trim((string) $name) : '';
    }

    /**
     * What goes in `instructor_name`: the string the caller typed, frozen beside the
     * resolved teacher_id, because the instructor's user row can be renamed or removed
     * later and the batch should still record who was booked to teach it. Falls back to
     * the assembled name when the cohort was opened by instructorId alone.
     *
     * @param  array<string, mixed>  $data
     */
    private function instructorLabel(array $data, Teacher $teacher): string
    {
        $typed = $this->typedInstructorName($data);

        if ($typed !== '') {
            return $typed;
        }

        // NOT NULL column, and a teacher whose user row is already gone would otherwise
        // write an empty string that reads as "nobody".
        return $this->assembledName($teacher) ?: 'Instructor #'.$teacher->id;
    }

    /** `users` has no name column — only first/middle/last (a documented project gotcha). */
    private function assembledName(Teacher $teacher): string
    {
        return (string) ($teacher->employee?->user?->full_name ?? '');
    }

    /**
     * The seven day codes turned into Carbon `dayOfWeek` numbers, refusing an empty or
     * unknown set (spec §4.2 step 2) — an empty schedule generates nothing and would
     * report success over a cohort with no timetable.
     *
     * The map is `CourseBatch::DAY_NUMBERS`, shared with the seeder. It is NOT
     * App\Enums\DayOfWeek: that enum holds 'Monday'-style names and would reject every
     * legal payload the contract sends.
     *
     * @param  mixed  $days
     * @return array{codes: list<string>, numbers: list<int>}
     */
    private function scheduleDays($days): array
    {
        $days = is_array($days) ? $days : [];
        $codes = [];

        foreach ($days as $day) {
            if (! is_scalar($day) || ! array_key_exists((string) $day, CourseBatch::DAY_NUMBERS)) {
                throw ValidationException::withMessages([
                    'scheduleDays' => 'Every scheduled day must be one of '
                        .implode(', ', array_keys(CourseBatch::DAY_NUMBERS)).'.',
                ]);
            }

            // Deduplicated: ['SUN','SUN'] is one weekday, and storing it twice would make
            // the row disagree with the timetable generated from it.
            $codes[(string) $day] = true;
        }

        if ($codes === []) {
            throw ValidationException::withMessages([
                'scheduleDays' => 'A batch needs at least one scheduled day.',
            ]);
        }

        $codes = array_keys($codes);

        return [
            'codes' => $codes,
            'numbers' => array_map(fn (string $code) => CourseBatch::DAY_NUMBERS[$code], $codes),
        ];
    }

    /** @param  mixed  $value */
    private function sessionCount($value): int
    {
        $total = is_numeric($value) ? (int) $value : 0;

        if ($total < 1 || $total > self::MAX_SESSIONS) {
            throw ValidationException::withMessages([
                'totalSessions' => 'A batch runs between 1 and '.self::MAX_SESSIONS.' sessions.',
            ]);
        }

        return $total;
    }

    /** @param  mixed  $value */
    private function maxCapacity($value): int
    {
        $capacity = is_numeric($value) ? (int) $value : 0;

        if ($capacity < 1 || $capacity > 65535) {
            // 65535 is the unsignedSmallInteger ceiling: past it MySQL truncates and
            // SQLite stores the number whole, so the same request would produce two
            // different cohorts on the two drivers.
            throw ValidationException::withMessages([
                'maxCapacity' => 'A batch holds between 1 and 65535 students.',
            ]);
        }

        return $capacity;
    }

    /**
     * The day the walk starts from. Parsed behind a guard because the service is called
     * directly as well as through the FormRequest, and Carbon::parse('next tuesdayish')
     * throws an InvalidFormatException that would surface as a 500 where the caller
     * deserves a 422.
     *
     * @param  mixed  $value
     */
    private function startDate($value): Carbon
    {
        if (! is_scalar($value) || (string) $value === '') {
            throw ValidationException::withMessages([
                'startDate' => 'A batch needs a start date.',
            ]);
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'startDate' => 'The start date is not a date this API can read.',
            ]);
        }
    }

    /**
     * Every closed day that applies to this branch: its own rows AND the institute-wide
     * ones, which are the rows with a NULL branch_id.
     *
     * withoutGlobalScope('branch') rather than the trait's own filter, because that filter
     * is `where branch_id = X` and NULL is never equal to anything — the national holidays
     * would drop out of the set entirely and the generator would schedule a session on Eid.
     *
     * Kept as [start, end] pairs rather than expanded into a set of dates: a single long
     * range would otherwise become thousands of array keys for a walk that only ever asks
     * about a few dozen days.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function holidayRanges(int $branchId): array
    {
        return Holiday::withoutGlobalScope('branch')
            // Grouped, not chained: an ungrouped orWhereNull would escape any predicate
            // added above it and hand back every branch's closed days.
            ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->get(['start_date', 'end_date'])
            // Normalised through Carbon rather than compared raw. `holidays` has no casts,
            // so a row written by a model that had one carries '2026-08-15 00:00:00' on
            // SQLite and '2026-08-15' on MySQL, and a raw string comparison would agree
            // with one driver and skip the holiday on the other.
            ->map(fn (Holiday $holiday) => [
                Carbon::parse($holiday->start_date)->toDateString(),
                Carbon::parse($holiday->end_date)->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Walk forward from $start emitting one date per scheduled weekday until $total of
     * them exist, skipping holidays — a cohort that would have ended on a closed day runs
     * one day longer instead of quietly losing a session (spec §2.1).
     *
     * Dates are compared as 'Y-m-d' strings, which sort chronologically, so nothing here
     * depends on a driver's date semantics.
     *
     * @param  array{codes: list<string>, numbers: list<int>}  $days
     * @param  list<array{0: string, 1: string}>  $holidays
     * @return list<string>
     */
    private function sessionDates(Carbon $start, array $days, int $total, array $holidays): array
    {
        $cursor = $start->copy();
        $dates = [];
        $limit = $total * self::DAYS_PER_SESSION;

        while (count($dates) < $total && $limit-- > 0) {
            $date = $cursor->toDateString();

            if (in_array($cursor->dayOfWeek, $days['numbers'], true) && ! $this->isHoliday($date, $holidays)) {
                $dates[] = $date;
            }

            $cursor->addDay();
        }

        if (count($dates) < $total) {
            // Refused, never truncated. A short timetable would be a cohort that quietly
            // teaches fewer sessions than it sold, and it would look exactly like a
            // correct one on every screen.
            throw ValidationException::withMessages([
                'scheduleDays' => 'Only '.count($dates).' of '.$total.' sessions could be placed on '
                    .implode(', ', $days['codes']).' from '.$start->toDateString()
                    .'; the rest fall on holidays.',
            ]);
        }

        return $dates;
    }

    /** @param  list<array{0: string, 1: string}>  $holidays */
    private function isHoliday(string $date, array $holidays): bool
    {
        foreach ($holidays as [$from, $to]) {
            if ($date >= $from && $date <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The timetable itself: one `lesson_plans` row per session, and one
     * `course_batch_sessions` row pointing at it.
     *
     * The lesson plan is what makes the cohort bookable — `student_session_reservations`
     * books against a lesson plan, not against a batch — and it is created fresh per
     * session rather than reused for a teacher who already has a plan that day, because
     * LessonPlan::batchSession() is a hasOne and a shared plan would make two cohorts
     * claim the same row.
     *
     * @param  list<string>  $dates
     */
    private function writeTimetable(CourseBatch $batch, int $teacherId, array $dates): void
    {
        $now = now();
        $rows = [];

        foreach ($dates as $position => $date) {
            $plan = LessonPlan::create([
                'teacher_id' => $teacherId,
                // `lesson_plans.plan_date` is a STRING column, not a date one: every
                // comparison on it anywhere in this app is a string comparison, so it has
                // to be written as 'Y-m-d' and nothing else. A Carbon here would be
                // stored as 'Y-m-d H:i:s' and stop matching every existing query.
                'plan_date' => $date,
            ]);

            $rows[] = [
                'course_batch_id' => $batch->id,
                'lesson_plan_id' => $plan->id,
                'sequence' => $position + 1,   // contiguous from 1, per spec §3.3
                'session_date' => $date,
                // insert() bypasses Eloquent, so the timestamps are stamped by hand —
                // the columns are NOT NULL. One statement rather than 365, which is the
                // whole reason this is not a create() in the loop.
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        CourseBatchSession::insert($rows);
    }

    /**
     * The relations CourseBatchResource reads, loaded in one go rather than one query per
     * key.
     *
     * `teacher.employee.user` is deliberately NOT among them: Employee carries
     * BelongsToBranch, whose global scope would null the employee out for an instructor
     * attached to another branch and turn a present name into a missing one. The frozen
     * `instructor_name` on the row carries the identity anyway — that is what it is for.
     */
    private function withContext(CourseBatch $batch): CourseBatch
    {
        return $batch->load(['course', 'branch', 'sessions']);
    }
}
