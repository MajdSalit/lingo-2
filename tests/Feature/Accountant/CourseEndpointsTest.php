<?php

namespace Tests\Feature\Accountant;

use App\Models\Area;
use App\Models\Branch;
use App\Models\Course;
use App\Models\CourseBatch;
use App\Models\Employee;
use App\Models\LessonPlan;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The three course endpoints over HTTP: the list with its occupancy, the cohort
 * generator, and the still-stubbed contract PDF.
 *
 * What generation does is pinned in BatchScheduleGenerationTest; what is asserted here is
 * what only the HTTP layer can get wrong — the envelope, the branch rules of spec §4.1,
 * the FormRequest's bounds, and the occupancy arithmetic of spec §2.2.
 *
 * The occupancy figures are asserted as NUMBERS against a fixture whose every enrolment
 * is written out below. "The key is present" would pass against a divide-by-zero guarded
 * with a 0, which is exactly the bug §2.2 exists to prevent.
 */
class CourseEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $damascus;

    private Branch $aleppo;

    private User $user;

    private Employee $employee;

    private Course $sized;         // capacity 20, 5 enrolled  -> 25.0%

    private Course $full;          // capacity 10, 8 enrolled  -> 80.0%

    private Course $unsized;       // capacity null            -> excluded

    private Course $zeroSeats;     // capacity 0               -> excluded

    private Teacher $teacher;

    /** @var array<int, Student> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->aleppo = Branch::factory()->create(['name' => 'Aleppo']);

        $this->user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->damascus->id,
        ]);

        $instructor = User::factory()->create([
            'first_name' => 'Lina', 'middle_name' => 'Nabil', 'last_name' => 'Khoury',
        ]);
        $this->teacher = Teacher::factory()->create([
            'employee_id' => Employee::factory()->create([
                'user_id' => $instructor->id, 'branch_id' => $this->damascus->id,
            ])->id,
        ]);

        // One area for every student, so eight students cost eight users and not eight
        // governorate chains.
        Area::factory()->create();

        for ($i = 0; $i < 8; $i++) {
            $this->students[] = Student::factory()->create();
        }

        $this->sized = $this->course('English B1', 20, 1000000);
        $this->full = $this->course('French A1', 10, 500000);
        $this->unsized = $this->course('German A2', null, 900000);
        $this->zeroSeats = $this->course('Spanish A1', 0, 800000);

        $this->enrol($this->sized, 5);
        $this->enrol($this->full, 8);
        // Two withdrawals on top, which must NOT count: "live" is withdrawn_at IS NULL,
        // FinancialReportService::enrolments()'s definition verbatim.
        $this->enrol($this->full, 2, withdrawn: true);
        $this->enrol($this->unsized, 2);
        $this->enrol($this->zeroSeats, 1);

        Sanctum::actingAs($this->user);
    }

    private function course(string $name, ?int $capacity, int $priceSypNew): Course
    {
        return Course::factory()->create([
            'branch_id' => $this->damascus->id,
            'course_name' => $name,
            'capacity' => $capacity,
            'price_in_new_syp' => $priceSypNew,
        ]);
    }

    private function enrol(Course $course, int $count, bool $withdrawn = false): void
    {
        for ($i = 0; $i < $count; $i++) {
            StudentCourse::withoutGlobalScopes()->create([
                'student_id' => $this->students[$i]->id,
                'course_id' => $course->id,
                'branch_id' => $this->damascus->id,
                'start_date' => now()->toDateString(),
                'paid' => 0,
                'total_price' => 1000,
                'withdrawn_at' => $withdrawn ? now() : null,
            ]);
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function batchBody(array $overrides = []): array
    {
        return array_merge([
            'courseId' => $this->sized->id,
            'instructorId' => $this->teacher->id,
            'startDate' => '2026-09-01',        // a Tuesday
            'scheduleDays' => ['SUN', 'TUE', 'THU'],
            'totalSessions' => 6,
            'maxCapacity' => 20,
        ], $overrides);
    }

    // ---- GET /accountant/courses -------------------------------------------------------

    public function test_the_course_list_answers_with_the_envelope_and_the_branchs_courses(): void
    {
        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Courses retrieved successfully.')
            ->assertJsonCount(4, 'data.courses')
            ->assertJsonPath('data.courses.0.id', $this->sized->id)
            ->assertJsonPath('data.courses.0.course_name', 'English B1')
            ->assertJsonPath('data.courses.0.branch_id', $this->damascus->id)
            ->assertJsonPath('data.courses.0.capacity', 20)
            ->assertJsonPath('data.courses.0.enrolled', 5)
            ->assertJsonPath('data.courses.0.batches_count', 0)
            // No pagination sibling: the endpoint returns the branch's whole catalogue,
            // because the stats are only true of the full set.
            ->assertJsonMissingPath('pagination');
    }

    /**
     * Spec §2.2, as arithmetic: 5/20 is 25%, 8/10 is 80%, and the two courses nobody
     * sized report nothing at all.
     */
    public function test_occupancy_is_enrolled_over_capacity_per_course(): void
    {
        $response = $this->getJson('/api/accountant/courses')->assertOk();

        $byId = collect($response->json('data.courses'))->keyBy('id');

        // Delta rather than assertSame: json_encode drops a zero fraction unless
        // JSON_PRESERVE_ZERO_FRACTION is passed, so 25.0 arrives as the integer 25 while
        // 52.5 below arrives as a float. The value is what is being asserted, not the
        // type the encoder happened to pick for it.
        $this->assertEqualsWithDelta(25.0, $byId[$this->sized->id]['occupancy_rate'], 0.001);
        $this->assertEqualsWithDelta(80.0, $byId[$this->full->id]['occupancy_rate'], 0.001);
        // 8 live, not 10: the two withdrawals are out.
        $this->assertSame(8, $byId[$this->full->id]['enrolled']);
    }

    /**
     * The exclusion of spec §2.2, both halves: a course with no capacity reports null
     * rather than 0%, and it is left OUT of the average rather than dragging it down with
     * a number nobody entered.
     *
     * (25.0 + 80.0) / 2 = 52.5. Counting the two unsized courses as 0% would give 26.25,
     * and dividing by their capacity would have thrown.
     */
    public function test_courses_with_no_capacity_report_null_and_are_left_out_of_the_average(): void
    {
        $response = $this->getJson('/api/accountant/courses')->assertOk();

        $byId = collect($response->json('data.courses'))->keyBy('id');

        $this->assertNull($byId[$this->unsized->id]['capacity']);
        $this->assertNull($byId[$this->unsized->id]['occupancy_rate']);
        $this->assertSame(2, $byId[$this->unsized->id]['enrolled']);

        $this->assertSame(0, $byId[$this->zeroSeats->id]['capacity']);
        $this->assertNull($byId[$this->zeroSeats->id]['occupancy_rate'],
            'a zero capacity was divided by, or counted as 0%');

        $response
            ->assertJsonPath('data.stats.total_courses', 4)
            ->assertJsonPath('data.stats.sized_courses', 2)
            ->assertJsonPath('data.stats.average_occupancy_rate', 52.5);
    }

    /** Every live enrolment on the page, including the ones on unsized courses. */
    public function test_the_stats_count_every_live_enrolment(): void
    {
        // 5 + 8 + 2 + 1 = 16, and the two withdrawals on `full` are not among them.
        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonPath('data.stats.total_enrolled', 16);
    }

    /**
     * `SUM(capacity × price_in_new_syp)` over the branch's sized courses — what the
     * institute would take at full occupancy, which is what "expected" means against a
     * capacity figure. 20 × 1,000,000 + 10 × 500,000 = 25,000,000.
     */
    public function test_expected_revenue_is_capacity_times_price_over_the_sized_courses(): void
    {
        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonPath('data.stats.total_expected_revenue_syp_new', 25000000);
    }

    /** A branch with no course sized at all must answer, not divide by zero. */
    public function test_a_branch_whose_courses_are_all_unsized_reports_a_zero_average_rather_than_crashing(): void
    {
        Course::factory()->create(['branch_id' => $this->aleppo->id, 'capacity' => null]);

        $aleppoUser = User::factory()->create();
        Employee::factory()->create(['user_id' => $aleppoUser->id, 'branch_id' => $this->aleppo->id]);
        Sanctum::actingAs($aleppoUser);

        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonPath('data.stats.sized_courses', 0)
            ->assertJsonPath('data.stats.average_occupancy_rate', 0)
            ->assertJsonPath('data.stats.total_expected_revenue_syp_new', 0);
    }

    /**
     * Spec §4.1: the list is the caller's own branch, because occupancy and expected
     * revenue are that branch's numbers. Spec §6 case 10 as well — the two branches must
     * not share a cache entry, which they would if the key did not carry the branch.
     */
    public function test_each_branch_sees_only_its_own_courses_and_never_the_others_cached_page(): void
    {
        $aleppoCourse = Course::factory()->create([
            'branch_id' => $this->aleppo->id, 'course_name' => 'Aleppo Turkish A1', 'capacity' => 30,
        ]);

        // Damascus reads first, which is what puts a page in the cache.
        $damascus = $this->getJson('/api/accountant/courses')->assertOk();
        $this->assertNotContains($aleppoCourse->id, array_column($damascus->json('data.courses'), 'id'));

        $aleppoUser = User::factory()->create();
        Employee::factory()->create(['user_id' => $aleppoUser->id, 'branch_id' => $this->aleppo->id]);
        Sanctum::actingAs($aleppoUser);

        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonCount(1, 'data.courses')
            ->assertJsonPath('data.courses.0.id', $aleppoCourse->id);
    }

    /** Opening a cohort moves `batches_count`, so the hour-long cached page has to go. */
    public function test_opening_a_batch_orphans_the_cached_course_list(): void
    {
        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonPath('data.courses.0.batches_count', 0);

        $this->postJson('/api/accountant/courses/batches', $this->batchBody())->assertCreated();

        $this->getJson('/api/accountant/courses')
            ->assertOk()
            ->assertJsonPath('data.courses.0.batches_count', 1);
    }

    public function test_an_account_with_no_employee_record_cannot_read_the_course_list(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/courses')
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');
    }

    // ---- POST /accountant/courses/batches ----------------------------------------------

    public function test_a_batch_is_created_with_its_generated_timetable_in_the_payload(): void
    {
        $response = $this->postJson('/api/accountant/courses/batches', $this->batchBody())
            ->assertCreated()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Session schedule generated successfully.')
            ->assertJsonPath('data.course_id', $this->sized->id)
            ->assertJsonPath('data.course_name', 'English B1')
            ->assertJsonPath('data.branch_id', $this->damascus->id)
            ->assertJsonPath('data.branch_name', 'Damascus')
            ->assertJsonPath('data.teacher_id', $this->teacher->id)
            ->assertJsonPath('data.instructor_name', 'Lina Nabil Khoury')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.total_sessions', 6)
            ->assertJsonPath('data.max_capacity', 20)
            ->assertJsonPath('data.schedule_days', ['SUN', 'TUE', 'THU'])
            ->assertJsonPath('data.start_date', '2026-09-01')
            ->assertJsonCount(6, 'data.sessions')
            ->assertJsonPath('data.sessions.0.sequence', 1)
            ->assertJsonPath('data.sessions.0.session_date', '2026-09-01')
            ->assertJsonPath('data.sessions.5.session_date', '2026-09-13');

        $batch = CourseBatch::firstOrFail();

        $this->assertSame('BATCH-'.$batch->id, $response->json('data.code'));
        $this->assertSame((int) $this->employee->id, (int) $batch->created_by);
        // Every session carries the lesson plan that makes it bookable.
        $this->assertSame(6, LessonPlan::count());
        $this->assertNotNull($response->json('data.sessions.0.lesson_plan_id'));
    }

    /** Spec §4.1: a cohort is opened at your own branch, and the refusal writes nothing. */
    public function test_a_batch_for_another_branch_is_refused_with_403(): void
    {
        $this->postJson('/api/accountant/courses/batches', $this->batchBody([
            'branchId' => $this->aleppo->id,
        ]))
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Unauthorized. You may only open a batch at your own branch.');

        $this->assertSame(0, CourseBatch::count());
        $this->assertSame(0, LessonPlan::count());
    }

    /**
     * The contract sends 'SUN'/'TUE'/'THU'. App\Enums\DayOfWeek holds 'Monday'-style
     * names, so a FormRequest validating against that enum would reject every legal
     * payload — this pins the codes that are actually accepted.
     */
    public function test_an_unknown_day_code_is_refused_by_the_form_request(): void
    {
        $this->postJson('/api/accountant/courses/batches', $this->batchBody([
            'scheduleDays' => ['Monday'],
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('scheduleDays.0');

        $this->postJson('/api/accountant/courses/batches', $this->batchBody([
            'scheduleDays' => [],
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('scheduleDays');
    }

    public function test_the_session_count_is_bounded(): void
    {
        $this->postJson('/api/accountant/courses/batches', $this->batchBody(['totalSessions' => 400]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('totalSessions');

        $this->postJson('/api/accountant/courses/batches', $this->batchBody(['maxCapacity' => 0]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('maxCapacity');
    }

    public function test_an_unknown_course_is_refused_with_422(): void
    {
        $this->postJson('/api/accountant/courses/batches', $this->batchBody(['courseId' => 999999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('courseId');
    }

    public function test_an_account_with_no_employee_record_cannot_open_a_batch(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/accountant/courses/batches', $this->batchBody())
            ->assertStatus(403)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');
    }

    // ---- GET /accountant/courses/{id}/contract-pdf --------------------------------------

    /**
     * STUBBED, exactly as POST /reports/export is: barryvdh/laravel-dompdf is still absent
     * from composer.json (spec §2.7), so the endpoint returns its URL contract and
     * generates nothing. The shape is what is pinned here, not a file.
     */
    public function test_the_contract_pdf_returns_the_url_contract(): void
    {
        $response = $this->getJson('/api/accountant/courses/'.$this->sized->id.'/contract-pdf')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Course contract generated successfully.')
            ->assertJsonStructure(['data' => ['download_url', 'file_name', 'expires_at']]);

        $this->assertStringContainsString('course_contract_'.$this->sized->id, $response->json('data.file_name'));
        $this->assertStringEndsWith('.pdf', $response->json('data.file_name'));
        $this->assertStringContainsString($response->json('data.file_name'), $response->json('data.download_url'));
    }

    /** A download URL for a course that does not exist is a 200 nobody can act on. */
    public function test_the_contract_pdf_of_an_unknown_course_is_a_404(): void
    {
        $this->getJson('/api/accountant/courses/999999/contract-pdf')->assertStatus(404);
    }

    public function test_the_course_endpoints_are_behind_sanctum(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/accountant/courses')->assertStatus(401);
        $this->postJson('/api/accountant/courses/batches', $this->batchBody())->assertStatus(401);
        $this->getJson('/api/accountant/courses/'.$this->sized->id.'/contract-pdf')->assertStatus(401);
    }
}
