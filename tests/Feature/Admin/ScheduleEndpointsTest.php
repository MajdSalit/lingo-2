<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Language;
use App\Models\LanguageSessionDuration;
use App\Models\LessonPlan;
use App\Models\Level;
use App\Models\ManagerAppointment;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The four Schedule endpoints over HTTP (spec §5.4).
 *
 * What is asserted here is mostly the three places the contract and the schema disagree,
 * because those are the places a later change can quietly break the calendar:
 *
 *  - `endTime` is start + the language's configured minutes, and 0 minutes when the
 *    language has no duration row — never a guessed 60.
 *  - `courseCode` is synthesised from language + level.
 *  - a multi-day holiday is expanded into one item per day, and the pagination counts
 *    those days rather than the rows they came from.
 */
class ScheduleEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private Language $english;

    private Course $course;

    private Teacher $samer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Aleppo']);

        $this->user = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->branch->id,
            'job_title' => 'Admin',
        ]);

        $this->english = Language::factory()->create(['name' => 'English']);
        LanguageSessionDuration::create([
            'language_id' => $this->english->id, 'duration_minutes' => 60,
        ]);

        $b1 = Level::factory()->create(['name' => 'B1']);
        $this->course = Course::factory()->create([
            'course_name' => 'English B1',
            'branch_id' => $this->branch->id,
            'language_id' => $this->english->id,
            'level_id' => $b1->id,
        ]);

        // Two instructors at this branch, one at the other. The roster is sorted by
        // name, so Samer leads and Yara follows.
        $this->samer = $this->makeTeacher('Samer', 'Haddad', $this->branch->id);
        $this->makeTeacher('Yara', 'Nasser', $this->branch->id);
        $this->makeTeacher('Omar', 'Khalil', $this->otherBranch->id);

        // Maya, enrolled at this branch, sitting a 09:00 session on 7 Dec 2026.
        $maya = Student::factory()->create([
            'user_id' => User::factory()->create([
                'first_name' => 'Maya', 'middle_name' => '', 'last_name' => 'Abo Dehn',
            ])->id,
        ]);
        $enrolment = StudentCourse::create([
            'student_id' => $maya->id,
            'course_id' => $this->course->id,
            'branch_id' => $this->branch->id,
            'start_date' => '2026-11-01',
            'paid' => 0,
            'total_price' => 150000,
        ]);

        StudentSessionReservation::create([
            'lesson_plan_id' => LessonPlan::create([
                'teacher_id' => $this->samer->id, 'plan_date' => '2026-12-07',
            ])->id,
            'student_course_id' => $enrolment->id,
            'session_date' => '2026-12-07 09:00:00',
            'session_type' => 'on-site',
        ]);

        ManagerAppointment::create([
            'branch_id' => $this->branch->id,
            'appointment_date' => '2026-12-07',
            'appointment_hour' => '14:00:00',
            'appointer_name' => 'John Smith',
        ]);
        ManagerAppointment::create([
            'branch_id' => $this->otherBranch->id,
            'appointment_date' => '2026-12-07',
            'appointment_hour' => '15:00:00',
            'appointer_name' => 'Someone Else',
        ]);

        Holiday::create([
            'branch_id' => $this->branch->id, 'holiday_name' => 'Labor Day',
            'start_date' => '2026-05-01', 'end_date' => '2026-05-01',
        ]);
    }

    private function makeTeacher(string $first, string $last, int $branchId): Teacher
    {
        return Teacher::factory()->create([
            'employee_id' => Employee::factory()->create([
                'user_id' => User::factory()->create([
                    'first_name' => $first, 'middle_name' => '', 'last_name' => $last,
                ])->id,
                'branch_id' => $branchId,
                'job_title' => 'Instructor',
            ])->id,
        ]);
    }

    public function test_sessions_end_time_is_start_plus_the_language_duration(): void
    {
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

    /** A language with no duration row must not produce a null, a crash, or a guessed 60. */
    public function test_a_session_without_a_language_duration_reports_endtime_equal_to_start(): void
    {
        LanguageSessionDuration::where('language_id', $this->english->id)->delete();

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getScheduleSessions?date=2026-12-07')
            ->assertOk()
            ->assertJsonPath('data.sessions.0.endTime', '09:00');
    }

    public function test_the_course_code_is_synthesised_from_language_and_level(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getScheduleSessions?date=2026-12-07')
            ->assertJsonPath('data.sessions.0.courseCode', 'ENG-B1')
            ->assertJsonPath('data.sessions.0.courseName', 'English B1')
            ->assertJsonPath('data.sessions.0.teacherName', 'Samer Haddad')
            ->assertJsonPath('data.sessions.0.studentName', 'Maya Abo Dehn');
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

    public function test_a_malformed_date_is_refused(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getScheduleSessions?date=07-12-2026')->assertStatus(422);
    }

    public function test_appointments_map_the_column_names_the_contract_uses(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getAppointments')
            ->assertOk()
            ->assertJsonPath('message', 'Appointments retrieved successfully.')
            ->assertJsonCount(1, 'data.items')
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

    /**
     * The pagination counts expanded days, not rows. Counting rows would report
     * "2 items" for a response carrying 4, and the frontend's page maths breaks on it.
     */
    public function test_the_pagination_counts_days_and_not_rows(): void
    {
        Holiday::create(['branch_id' => $this->branch->id, 'holiday_name' => 'Eid',
            'start_date' => '2026-05-01', 'end_date' => '2026-05-03']);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getHolidays')
            ->assertOk()
            ->assertJsonPath('data.pagination.totalItems', 4)
            ->assertJsonCount(4, 'data.items');
    }

    public function test_a_single_day_holiday_returns_one_item(): void
    {
        Sanctum::actingAs($this->user);

        $items = $this->getJson('/api/getHolidays')->json('data.items');
        $labor = array_values(array_filter($items, fn ($i) => $i['holidayName'] === 'Labor Day'));

        $this->assertCount(1, $labor);
        $this->assertSame('2026-05-01', $labor[0]['date']);
    }

    public function test_another_branchs_holidays_are_not_listed(): void
    {
        Holiday::create(['branch_id' => $this->otherBranch->id, 'holiday_name' => 'Aleppo Day',
            'start_date' => '2026-06-01', 'end_date' => '2026-06-01']);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getHolidays')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.holidayName', 'Labor Day');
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

    public function test_adding_a_holiday_without_a_name_is_refused(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/addHoliday', ['date' => '2026-05-01'])->assertStatus(422);
    }

    public function test_the_schedule_endpoints_require_authentication(): void
    {
        $this->getJson('/api/getScheduleSessions?date=2026-12-07')->assertStatus(401);
        $this->getJson('/api/getAppointments')->assertStatus(401);
        $this->getJson('/api/getHolidays')->assertStatus(401);
        $this->postJson('/api/addHoliday', ['date' => '2026-05-01', 'holidayName' => 'X'])
            ->assertStatus(401);
    }

    public function test_a_user_without_a_branch_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/getHolidays')
            ->assertStatus(403);
    }
}
