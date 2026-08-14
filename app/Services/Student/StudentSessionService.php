<?php

namespace App\Services\Student;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Interfaces\Student\StudentSessionServiceInterface;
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
            $enrolment = StudentCourse::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->where('course_id', $data['course_id'])
                ->firstOrFail();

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
}
