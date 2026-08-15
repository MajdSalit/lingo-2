<?php

namespace App\Services\Student;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Interfaces\Student\StudentSessionServiceInterface;
use App\Models\Holiday;
use App\Models\InstituteFinancialPolicy;
use App\Models\LessonPlan;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherCourse;
use App\Models\TeacherWorkHourSchedule;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

        // Every branch-scoped relation is unscoped: a student's enrolments span
        // branches, but BelongsToBranch would pin these reads to one.
        return StudentSessionReservation::with([
            'lessonPlan.teacher',
            'lessonPlan.teacher.employee' => fn ($query) => $query->withoutGlobalScope('branch'),
            'lessonPlan.teacher.employee.user',
            'studentCourse' => fn ($query) => $query->withoutGlobalScopes(),
            'studentCourse.course' => fn ($query) => $query->withoutGlobalScope('branch'),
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
            ->with([
                'teacher',
                'teacher.employee' => fn ($query) => $query->withoutGlobalScope('branch'),
                'teacher.employee.user',
            ])
            ->where('course_id', $courseId)
            ->get();
    }

    #[Override]
    public function getInstructorSchedule(int $teacherId, ?int $branchId): array
    {
        $teacher = Teacher::with([
            'employee' => fn ($query) => $query->withoutGlobalScope('branch'),
            'employee.user',
        ])->find($teacherId);

        $schedules = TeacherWorkHourSchedule::withoutGlobalScopes()
            ->where('teacher_id', $teacherId)
            ->get()
            ->keyBy(fn ($row) => $row->day instanceof DayOfWeek ? $row->day->value : $row->day);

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
            $end = Carbon::parse($holiday->end_date);
            while ($cursor->lessThanOrEqualTo($end)) {
                $unavailable[] = $cursor->toDateString();
                $cursor->addDay();
            }
        }
        $unavailable = array_values(array_unique($unavailable));

        $slots = [];
        $cursor = now()->startOfDay();
        for ($day = 0; $day < self::SCHEDULE_HORIZON_DAYS; $day++, $cursor->addDay()) {
            $dayName = $cursor->format('l');

            if (! $schedules->has($dayName) || in_array($cursor->toDateString(), $unavailable, true)) {
                continue;
            }

            $schedule = $schedules->get($dayName);
            $times = [];

            // Hourly slots; the end hour is exclusive, so 08:00-11:00 gives 08, 09, 10.
            $hour = Carbon::parse($cursor->toDateString().' '.$schedule->start_hour);
            $stop = Carbon::parse($cursor->toDateString().' '.$schedule->end_hour);

            while ($hour->lessThan($stop)) {
                if (! in_array($hour->format('Y-m-d H:i'), $taken, true)) {
                    $times[] = $hour->format('H:i');
                }
                $hour->addHour();
            }

            if ($times !== []) {
                $slots[] = [
                    'date' => $cursor->toDateString(),
                    'day_name' => $dayName,
                    'times' => $times,
                ];
            }
        }

        return [
            'instructor_id' => $teacherId,
            'instructor_name' => $teacher?->employee?->user?->full_name,
            'available_slots' => $slots,
            'unavailable_dates' => $unavailable,
        ];
    }

    #[Override]
    public function bookSession(int $studentId, array $data): StudentSessionReservation
    {
        return DB::transaction(function () use ($studentId, $data) {
            // withoutGlobalScope('branch') rather than withoutGlobalScopes(): strip only
            // the scope that is actually in the way. The branch scope has to go — a
            // student's enrolments span branches, and the authenticated user may also
            // hold an employee row pinned to a different one — but stripping ALL scopes
            // would also drop any future SoftDeletes scope silently.
            //
            // NOTE: the task brief said this already made a soft-deleted enrolment
            // bookable. It did not. StudentCourse extends Pivot and does NOT use
            // SoftDeletes; student_course has withdrawn_at and no deleted_at column, so
            // there was no SoftDeletes scope to strip. The narrowing is correct as
            // hygiene, not as a bug fix.
            //
            // whereNull('withdrawn_at') + latest('id') mirrors
            // StudentFinanceService::activeEnrolment(). student_course carries no unique
            // index on (student_id, course_id) and re-enrolment is expected, so the bare
            // pair matched the LOWEST-id row: a student who had withdrawn from a course
            // and re-enrolled booked against the dead enrolment. Because the settled old
            // row shows nothing outstanding, the unpaid-balance guard below read it and
            // waved every booking through, and the reservations were attached to an
            // enrolment nobody is teaching.
            $enrolment = StudentCourse::withoutGlobalScope('branch')
                ->where('student_id', $studentId)
                ->where('course_id', $data['course_id'])
                ->whereNull('withdrawn_at')
                ->latest('id')
                ->firstOrFail();

            $this->assertReservationAllowed($enrolment);

            $when = Carbon::parse($data['date'].' '.$data['time']);

            // A reservation requires a lesson_plan_id, and lesson_plans is keyed by
            // (teacher, date) — reuse the teacher's plan for that day or open one.
            $lessonPlan = LessonPlan::firstOrCreate([
                'teacher_id' => $data['instructor_id'],
                'plan_date' => $when->toDateString(),
            ]);

            return StudentSessionReservation::create([
                'lesson_plan_id' => $lessonPlan->id,
                'student_course_id' => $enrolment->id,
                'session_date' => $when,
                'dual_session' => false,
                'is_fixed' => false,
                'session_type' => $data['session_type'],
                'attended' => AttendanceStatus::SCHEDULED,
                'session_content' => null,
            ]);
        });
    }

    /**
     * Refuse a new reservation once a student carrying an unpaid balance is already
     * holding the branch's allowance of upcoming sessions.
     *
     * Deliberately permissive at every uncertain edge. No policy row means allow — a
     * branch nobody has configured must not silently stop taking bookings — and so does
     * a settled balance, whatever the allowance says.
     *
     * Only UPCOMING, still-scheduled reservations count, which makes the restriction
     * self-clearing: it lifts the moment the student pays, and sessions they have
     * already sat never accumulate against them.
     */
    private function assertReservationAllowed(StudentCourse $enrolment): void
    {
        // Branch-scoped read done explicitly: this runs as the STUDENT, whose own
        // employee row (if any) may point at another branch entirely, so the global
        // scope would look up the wrong branch's policy or none at all.
        $policy = InstituteFinancialPolicy::withoutGlobalScope('branch')
            ->where('branch_id', $enrolment->branch_id)
            ->first();

        if ($policy === null || ! $policy->block_unpaid_reservations) {
            return;
        }

        // Same definition of "outstanding" the accountant's dues list uses: the course
        // fee still owed, plus every fine not yet settled.
        $finesOutstanding = (float) StudentFine::withoutGlobalScope('branch')
            ->where('student_course_id', $enrolment->id)
            ->whereColumn('paid_amount', '<', 'amount')
            ->get()
            ->sum(fn (StudentFine $fine) => $fine->outstanding);

        $outstanding = ((float) $enrolment->total_price - (float) $enrolment->paid) + $finesOutstanding;

        if ($outstanding <= 0) {
            return;
        }

        $upcoming = StudentSessionReservation::where('student_course_id', $enrolment->id)
            ->where('session_date', '>=', now())
            ->where('attended', AttendanceStatus::SCHEDULED->value)
            ->count();

        if ($upcoming < $policy->unpaid_session_allowance) {
            return;
        }

        throw ValidationException::withMessages([
            'enrolment' => "You have an outstanding balance of {$outstanding} and are already holding "
                ."{$upcoming} upcoming sessions. Please settle your balance before booking another.",
        ]);
    }
}
