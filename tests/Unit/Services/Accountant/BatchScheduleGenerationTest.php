<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\BatchStatus;
use App\Exceptions\Accountant\AccountantApiException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Course;
use App\Models\CourseBatch;
use App\Models\CourseBatchSession;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LessonPlan;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Accountant\CourseBatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Timetable generation — the actual work of `POST /accountant/courses/batches`, since the
 * contract's success message is تم توليد جدول الجلسات بنجاح.
 *
 * Dates are hard-coded rather than derived from `now()`. A schedule test that computes its
 * own expectation from the same day map the service uses agrees with the service by
 * construction and would pass with 'THU' mapped to Wednesday; 2026-09-01 is a Tuesday and
 * that is checked here by writing the day out.
 *
 * Every refusal is asserted twice — the exception AND the database being untouched. A
 * cohort whose schedule cannot be generated must not exist, and half a timetable is worse
 * than none: it reads as a running course with sessions silently missing from the middle.
 */
class BatchScheduleGenerationTest extends TestCase
{
    use RefreshDatabase;

    /** 2026-09-01 is a Tuesday. Every expectation below is written from that fact. */
    private const START = '2026-09-01';

    private Branch $damascus;

    private Branch $aleppo;

    private Employee $accountant;

    private Course $course;

    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->aleppo = Branch::factory()->create(['name' => 'Aleppo']);

        $this->accountant = Employee::factory()->create(['branch_id' => $this->damascus->id]);
        $this->course = Course::factory()->create([
            'branch_id' => $this->damascus->id,
            'course_name' => 'English B1',
        ]);

        $instructor = User::factory()->create([
            'first_name' => 'Lina', 'middle_name' => 'Nabil', 'last_name' => 'Khoury',
        ]);
        $this->teacher = Teacher::factory()->create([
            'employee_id' => Employee::factory()->create([
                'user_id' => $instructor->id,
                'branch_id' => $this->damascus->id,
            ])->id,
        ]);
    }

    private function service(): CourseBatchService
    {
        return new CourseBatchService;
    }

    /** @param  array<string, mixed>  $overrides */
    private function body(array $overrides = []): array
    {
        return array_merge([
            'courseId' => $this->course->id,
            'instructorId' => $this->teacher->id,
            'startDate' => self::START,
            'scheduleDays' => ['SUN', 'TUE', 'THU'],
            'totalSessions' => 6,
            'maxCapacity' => 20,
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    private function create(array $overrides = []): CourseBatch
    {
        return $this->service()->createBatch(
            $this->body($overrides), $this->damascus->id, $this->accountant->id
        );
    }

    private function holiday(?int $branchId, string $start, string $end): Holiday
    {
        return Holiday::withoutGlobalScopes()->create([
            'branch_id' => $branchId,
            'holiday_name' => 'Closed',
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }

    /** @return list<string> */
    private function dates(CourseBatch $batch): array
    {
        return CourseBatchSession::where('course_batch_id', $batch->id)
            ->orderBy('sequence')
            ->get()
            ->map(fn (CourseBatchSession $session) => $session->session_date->toDateString())
            ->all();
    }

    /**
     * The base case: exactly `totalSessions` rows, on the scheduled weekdays only, in
     * order, starting on the requested day because it happens to be one of them.
     */
    public function test_generation_lands_exactly_the_requested_number_of_sessions_on_the_scheduled_weekdays(): void
    {
        $batch = $this->create();

        $this->assertSame([
            '2026-09-01',   // Tuesday, the requested start
            '2026-09-03',   // Thursday
            '2026-09-06',   // Sunday
            '2026-09-08',   // Tuesday
            '2026-09-10',   // Thursday
            '2026-09-13',   // Sunday
        ], $this->dates($batch));

        $this->assertSame(6, CourseBatchSession::where('course_batch_id', $batch->id)->count());
        $this->assertSame(6, (int) $batch->total_sessions);
    }

    /**
     * `sequence` is contiguous from 1, which is what makes "session 7 of 12" mean anything
     * and what the unique(course_batch_id, sequence) index is there to protect.
     */
    public function test_the_sequence_runs_contiguously_from_one(): void
    {
        $batch = $this->create(['totalSessions' => 9]);

        $sequences = CourseBatchSession::where('course_batch_id', $batch->id)
            ->orderBy('sequence')->pluck('sequence')->all();

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], array_map('intval', $sequences));
    }

    /**
     * The branch's own closed days are skipped — and the cohort runs one day LONGER rather
     * than quietly teaching five sessions where six were sold.
     */
    public function test_a_branch_holiday_is_skipped_and_the_cohort_runs_longer_instead_of_shorter(): void
    {
        $this->holiday($this->damascus->id, '2026-09-06', '2026-09-06');

        $batch = $this->create();

        $this->assertSame([
            '2026-09-01', '2026-09-03',
            // 2026-09-06 is the Sunday that was closed.
            '2026-09-08', '2026-09-10', '2026-09-13',
            '2026-09-15',   // the Tuesday the cohort gained at the far end
        ], $this->dates($batch));

        $this->assertCount(6, $this->dates($batch));
        $this->assertNotContains('2026-09-06', $this->dates($batch));
    }

    /**
     * Institute-wide holidays are the rows with a NULL branch_id, and they are the ones a
     * `where branch_id = X` predicate silently drops — NULL is never equal to anything. A
     * generator that missed them would schedule a cohort straight through Eid.
     */
    public function test_an_institute_wide_holiday_with_no_branch_is_skipped_too(): void
    {
        $this->holiday(null, '2026-09-03', '2026-09-06');

        $batch = $this->create();

        $this->assertSame([
            '2026-09-01',
            // 2026-09-03 and 2026-09-06 both fall inside the national closure.
            '2026-09-08', '2026-09-10', '2026-09-13', '2026-09-15', '2026-09-17',
        ], $this->dates($batch));
    }

    /** Another branch's closure is not this branch's closure. */
    public function test_another_branchs_holiday_does_not_move_this_branchs_schedule(): void
    {
        $this->holiday($this->aleppo->id, '2026-09-06', '2026-09-06');

        $this->assertContains('2026-09-06', $this->dates($this->create()));
    }

    /**
     * The batch's `start_date` is the first session that was really generated, not the day
     * the caller typed: ask for a Tuesday start on a Sunday-only schedule and the cohort
     * starts on the Sunday. Storing the Tuesday would put a start date on the row that no
     * session ever falls on.
     */
    public function test_the_start_date_is_the_first_generated_session_not_the_requested_day(): void
    {
        $batch = $this->create(['scheduleDays' => ['SUN'], 'totalSessions' => 3]);

        $this->assertSame('2026-09-06', $batch->start_date->toDateString());
        $this->assertSame(['2026-09-06', '2026-09-13', '2026-09-20'], $this->dates($batch));
    }

    /**
     * Each session carries its own `lesson_plans` row for the instructor — the link that
     * keeps student_session_reservations, which books against a lesson plan, working over
     * a cohort it knows nothing about.
     *
     * `plan_date` is asserted as a raw 'Y-m-d' string on purpose: the column is a STRING,
     * not a date, so every comparison on it anywhere in this app is a string comparison
     * and a Carbon written there would land as 'Y-m-d H:i:s' and match nothing.
     */
    public function test_every_session_gets_a_linked_lesson_plan_dated_as_a_plain_string(): void
    {
        $batch = $this->create(['totalSessions' => 3]);

        $sessions = CourseBatchSession::where('course_batch_id', $batch->id)->orderBy('sequence')->get();

        $this->assertSame(3, LessonPlan::count());
        $this->assertCount(3, $sessions->pluck('lesson_plan_id')->unique()->filter());

        foreach ($sessions as $session) {
            $plan = LessonPlan::find($session->lesson_plan_id);

            $this->assertNotNull($plan, 'session '.$session->sequence.' has no lesson plan');
            $this->assertSame((int) $this->teacher->id, (int) $plan->teacher_id);
            $this->assertSame($session->session_date->toDateString(), $plan->plan_date);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $plan->plan_date);
        }
    }

    /** `code` is derived from the row id, so the placeholder never survives the insert. */
    public function test_the_code_is_stamped_from_the_row_id(): void
    {
        $batch = $this->create();

        $this->assertSame('BATCH-'.$batch->id, $batch->code);
        $this->assertSame(BatchStatus::ACTIVE, $batch->status);
    }

    /**
     * THE case this transaction exists for: a failure part-way through generation leaves
     * no batch, no sessions and no lesson plans.
     *
     * The failure is injected through a query listener, which fires AFTER the statement
     * has run — so the rows really were written and really have to be rolled back. A
     * pre-flight check that refused before writing anything would prove nothing here.
     */
    public function test_a_failure_mid_generation_leaves_no_batch_no_sessions_and_no_lesson_plans(): void
    {
        $inserts = 0;

        DB::listen(function ($query) use (&$inserts) {
            if (str_contains(strtolower($query->sql), 'insert into')
                && str_contains($query->sql, 'lesson_plans')) {
                $inserts++;

                if ($inserts === 3) {
                    throw new \RuntimeException('the disk went away mid-generation');
                }
            }
        });

        try {
            $this->create(['totalSessions' => 8]);
            $this->fail('generation was expected to blow up on the third lesson plan');
        } catch (\RuntimeException $e) {
            $this->assertSame('the disk went away mid-generation', $e->getMessage());
        }

        $this->assertSame(3, $inserts, 'the failure did not happen part-way through');
        $this->assertSame(0, CourseBatch::count());
        $this->assertSame(0, CourseBatchSession::count());
        $this->assertSame(0, LessonPlan::count());
        // The audit line is written last inside the same transaction, so it goes with it.
        $this->assertSame(0, AuditLog::count());
    }

    /**
     * An empty schedule generates nothing and would otherwise report success over a cohort
     * with no timetable (spec §4.2 step 2).
     */
    public function test_an_empty_schedule_is_refused_and_writes_nothing(): void
    {
        $this->assertRefused(fn () => $this->create(['scheduleDays' => []]), 'scheduleDays');
    }

    /**
     * The day codes are the contract's, NOT App\Enums\DayOfWeek's 'Monday'-style names —
     * validating against that enum would reject every legal payload, so this pins both
     * halves: 'Monday' is refused and 'MON' is not.
     */
    public function test_the_day_codes_are_the_contracts_and_not_the_day_of_week_enums(): void
    {
        $this->assertRefused(fn () => $this->create(['scheduleDays' => ['Monday']]), 'scheduleDays');

        $batch = $this->create(['scheduleDays' => ['MON'], 'totalSessions' => 2]);

        $this->assertSame(['2026-09-07', '2026-09-14'], $this->dates($batch));
    }

    /** ['SUN','SUN'] is one weekday, and the stored row must say so too. */
    public function test_a_repeated_day_is_stored_and_generated_once(): void
    {
        $batch = $this->create(['scheduleDays' => ['SUN', 'SUN'], 'totalSessions' => 2]);

        $this->assertSame(['SUN'], $batch->schedule_days);
        $this->assertSame(['2026-09-06', '2026-09-13'], $this->dates($batch));
    }

    /**
     * A schedule that cannot be placed is refused outright rather than truncated. A short
     * timetable is a cohort that quietly teaches fewer sessions than it sold, and it looks
     * exactly like a correct one on every screen.
     */
    public function test_a_schedule_that_cannot_be_placed_is_refused_rather_than_shortened(): void
    {
        $this->holiday(null, '2026-09-01', '2027-06-01');

        $this->assertRefused(
            fn () => $this->create(['scheduleDays' => ['SUN'], 'totalSessions' => 2]),
            'scheduleDays'
        );
    }

    /** Spec §4.1: a cohort is opened at your own branch, and a refusal writes nothing. */
    public function test_a_foreign_branch_is_refused_with_403_and_writes_nothing(): void
    {
        try {
            $this->service()->createBatch(
                $this->body(['branchId' => $this->aleppo->id]),
                $this->damascus->id,
                $this->accountant->id
            );
            $this->fail('a batch was opened at another branch');
        } catch (AccountantApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(0, CourseBatch::count());
        $this->assertSame(0, LessonPlan::count());
    }

    /**
     * The course is resolved by id or by name — spec §4.2's "id or code", except `courses`
     * has no `code` column and `course_name` is the only textual handle it offers.
     */
    public function test_the_course_resolves_by_name_as_well_as_by_id(): void
    {
        $batch = $this->create(['courseId' => 'English B1']);

        $this->assertSame((int) $this->course->id, (int) $batch->course_id);
    }

    /** Another branch's course is not resolvable, and the refusal is a 422, not a leak. */
    public function test_a_course_at_another_branch_does_not_resolve(): void
    {
        $foreign = Course::factory()->create([
            'branch_id' => $this->aleppo->id, 'course_name' => 'Aleppo French A2',
        ]);

        $this->assertRefused(fn () => $this->create(['courseId' => $foreign->id]), 'courseId');
        $this->assertRefused(fn () => $this->create(['courseId' => 'Aleppo French A2']), 'courseId');
    }

    /**
     * The instructor resolves by name too, and the typed string is frozen on the row —
     * `users` can be renamed later and the batch should still record who was booked.
     */
    public function test_the_instructor_resolves_by_name_and_the_typed_name_is_frozen_on_the_row(): void
    {
        $batch = $this->create([
            'instructorId' => null,
            'instructorName' => 'Lina Nabil Khoury',
        ]);

        $this->assertSame((int) $this->teacher->id, (int) $batch->teacher_id);
        $this->assertSame('Lina Nabil Khoury', $batch->instructor_name);
    }

    /** Opened by id alone, the row still has to name somebody — assembled from the user. */
    public function test_an_instructor_named_only_by_id_gets_the_assembled_name_on_the_row(): void
    {
        $this->assertSame('Lina Nabil Khoury', $this->create()->instructor_name);
    }

    /** A cohort with no instructor is not a cohort. */
    public function test_a_body_naming_no_instructor_at_all_is_refused(): void
    {
        $this->assertRefused(
            fn () => $this->create(['instructorId' => null, 'instructorName' => null]),
            'instructorId'
        );
    }

    public function test_an_unknown_instructor_name_is_refused(): void
    {
        $this->assertRefused(
            fn () => $this->create(['instructorId' => null, 'instructorName' => 'Nobody At All']),
            'instructorName'
        );
    }

    /**
     * The audit line of spec §2.3, written last inside the transaction that generated the
     * timetable it describes.
     */
    public function test_opening_a_batch_writes_one_audit_line(): void
    {
        $batch = $this->create();

        $line = AuditLog::latest('id')->first();

        $this->assertNotNull($line, 'no audit line was written for the batch');
        $this->assertSame(AuditAction::CREATE_BATCH, $line->action);
        $this->assertSame('CourseBatches', $line->entity_name);
        $this->assertSame((string) $batch->id, $line->entity_id);
        $this->assertSame('SUN,TUE,THU', $line->metadata['schedule_days']);
        $this->assertSame('2026-09-01', $line->metadata['first_session_date']);
        $this->assertSame('2026-09-13', $line->metadata['last_session_date']);
    }

    /**
     * A refusal is only correct if it also wrote nothing. Phase 1 shipped an endpoint that
     * answered 201 to a foreign branch and burned a drawer's one closure slot; a test that
     * checked only the exception would have passed against it.
     */
    private function assertRefused(callable $operation, string $field): void
    {
        $batches = CourseBatch::count();
        $plans = LessonPlan::count();

        try {
            $operation();
            $this->fail('the operation was expected to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($batches, CourseBatch::count(), 'a refused batch was still written');
        $this->assertSame($plans, LessonPlan::count(), 'a refused batch still wrote lesson plans');
    }
}
