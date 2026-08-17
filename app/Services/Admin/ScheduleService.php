<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\ScheduleServiceInterface;
use App\Models\Course;
use App\Models\Holiday;
use App\Models\ManagerAppointment;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Override;

/**
 * The day schedule, the manager's appointments, and the holiday calendar (spec §5.4).
 *
 * This service exists mostly to reconcile three fields the Postman contract shows with
 * a schema that does not carry them. None of the three is worth a migration — each is a
 * presentation of data already stored — so each is derived here, documented at the
 * method that derives it.
 */
class ScheduleService implements ScheduleServiceInterface
{
    #[Override]
    public function sessions(int $branchId, string $date): array
    {
        return [
            'date' => $date,
            'teachers' => $this->teacherRoster($branchId)->all(),
            'sessions' => $this->daySessions($branchId, $date)->all(),
        ];
    }

    #[Override]
    public function appointments(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        // withoutGlobalScope('branch'): the branch is an explicit argument here, so the
        // read must not also depend on who happens to be authenticated.
        return ManagerAppointment::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->orderBy('appointment_date')
            ->orderBy('appointment_hour')
            ->paginate($perPage);
    }

    /**
     * `holidays` stores `start_date`/`end_date`; the contract shows a single `date`.
     * Every row is expanded into one item per day it spans so the calendar can render
     * each cell without doing range maths of its own.
     *
     * The pagination is applied to the EXPANDED array, not to the query. Paginating the
     * query would make `totalItems` count rows rather than days, and a single ten-day
     * holiday would then answer "1 item" while returning ten — the frontend's page
     * arithmetic breaks on that.
     */
    #[Override]
    public function holidays(int $branchId, int $perPage = 10): array
    {
        $rows = Holiday::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        $days = [];

        foreach ($rows as $row) {
            $period = CarbonPeriod::create(
                Carbon::parse($row->start_date)->startOfDay(),
                Carbon::parse($row->end_date)->startOfDay(),
            );

            foreach ($period as $day) {
                $days[] = [
                    'holidayId' => $row->id,
                    'date' => $day->toDateString(),
                    'holidayName' => $row->holiday_name,
                    'description' => $row->description,
                ];
            }
        }

        $page = max(1, request()->integer('page', 1));
        $paginator = new LengthAwarePaginator(
            array_slice($days, ($page - 1) * $perPage, $perPage),
            count($days),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()],
        );

        return [
            'items' => $paginator->items(),
            'pagination' => [
                'totalItems' => $paginator->total(),
                'pageSize' => $paginator->perPage(),
                'currentPage' => $paginator->currentPage(),
                'totalPages' => $paginator->lastPage(),
                'nextPageUrl' => $paginator->nextPageUrl(),
            ],
        ];
    }

    /**
     * The contract sends one `date`; the table wants a range. A single-day holiday is a
     * range whose ends are equal, so the one date is written to both columns.
     *
     * branch_id is set explicitly — BelongsToBranch is read-side only and never
     * populates it on insert.
     */
    #[Override]
    public function storeHoliday(int $branchId, array $data): Holiday
    {
        return Holiday::create([
            'branch_id' => $branchId,
            'holiday_name' => $data['holidayName'],
            'start_date' => $data['date'],
            'end_date' => $data['date'],
            'description' => $data['description'] ?? null,
        ]);
    }

    /**
     * The branch's instructors. `teachers` has no branch_id — a teacher's branch lives
     * on their employee row — so the roster is filtered through that relation.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function teacherRoster(int $branchId): Collection
    {
        return Teacher::with('employee.user')
            ->whereHas('employee', fn ($query) => $query
                ->withoutGlobalScope('branch')
                ->where('employees.branch_id', $branchId))
            ->get()
            ->map(fn (Teacher $teacher) => [
                'teacherId' => $teacher->id,
                'teacherName' => $this->fullName($teacher->employee?->user),
            ])
            ->sortBy('teacherName')
            ->values();
    }

    /**
     * That day's bookings for the branch.
     *
     * `student_session_reservations` has no branch_id and no teacher_id. The branch is
     * reached through `student_course`, and the teacher through `lesson_plans`.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function daySessions(int $branchId, string $date): Collection
    {
        $reservations = StudentSessionReservation::query()
            ->whereDate('session_date', $date)
            ->whereHas('studentCourse', fn ($query) => $query
                ->withoutGlobalScope('branch')
                ->where('student_course.branch_id', $branchId))
            ->with([
                'studentCourse' => fn ($query) => $query->withoutGlobalScope('branch')->with([
                    'course' => fn ($course) => $course->withoutGlobalScope('branch')
                        ->with(['language.sessionDuration', 'level']),
                    'student.user',
                ]),
                'lessonPlan.teacher.employee.user',
            ])
            ->orderBy('session_date')
            ->orderBy('id')
            ->get();

        return $reservations->map(function (StudentSessionReservation $reservation) {
            $course = $reservation->studentCourse?->course;
            $start = Carbon::parse($reservation->session_date);

            return [
                'sessionId' => $reservation->id,
                'teacherId' => $reservation->lessonPlan?->teacher?->id,
                'teacherName' => $this->fullName($reservation->lessonPlan?->teacher?->employee?->user),
                'studentName' => $this->fullName($reservation->studentCourse?->student?->user),
                'courseId' => $course?->id,
                'courseName' => $course?->course_name,
                'courseCode' => $this->courseCode($course),
                'startTime' => $start->format('H:i'),
                'endTime' => $start->copy()->addMinutes($this->durationMinutes($course))->format('H:i'),
                'sessionType' => $reservation->session_type?->value,
                'attendance' => $reservation->attended?->value,
            ];
        })->values();
    }

    /**
     * A session's length is fixed per language (spec §2.1) and lives in
     * `language_session_durations`, reached course → language.
     *
     * A language with no duration row contributes 0, which makes `endTime` equal
     * `startTime` — a visibly wrong-looking row on the calendar, which is the point.
     * Guessing a default (60 is the tempting one) would render a plausible schedule
     * built on a number nobody configured. Seeding every language is an operational
     * prerequisite, not a code fix (spec §8 item 6).
     */
    private function durationMinutes(?Course $course): int
    {
        return (int) ($course?->language?->sessionDuration?->duration_minutes ?? 0);
    }

    /**
     * The contract shows a `courseCode` like "ENG-B1". No such column exists, on courses
     * or anywhere else. It is built here from the first three letters of the language and
     * the level name. Synthesised, not stored: two courses in the same language and level
     * produce the same code, which is fine for a schedule label and would not be fine as
     * an identifier. Never use it as a key.
     */
    private function courseCode(?Course $course): string
    {
        $language = strtoupper(substr($course?->language?->name ?? '???', 0, 3));

        return $language.'-'.($course?->level?->name ?? '?');
    }

    /** `User` has no `name` column — only first/middle/last. `$user->name` is null. */
    private function fullName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return trim(implode(' ', array_filter([
            $user->first_name, $user->middle_name, $user->last_name,
        ])));
    }
}
