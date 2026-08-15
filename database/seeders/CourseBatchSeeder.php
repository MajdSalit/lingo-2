<?php

namespace Database\Seeders;

use App\Enums\BatchStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A few cohorts with their full generated timetables, plus the one thing no endpoint in
 * this API can set: courses.capacity.
 *
 * Capacity is seeded here for the same reason branches.is_main_warehouse is seeded in
 * InventoryItemSeeder — GET /accountant/courses divides by it and nothing in the contract
 * writes it. The last two courses are deliberately left unsized so the average-occupancy
 * exclusion (spec §2.2) has a row to exercise straight out of a fresh seed.
 *
 * Only branches with staff get batches: created_by is an employee, and EmployeeSeeder
 * puts every employee in the first branch.
 *
 * The generation here mirrors what CourseBatchService will do at runtime — walk forward
 * from start_date, emit on each scheduled weekday, skip holidays, and give every session
 * its own lesson_plans row — because a seeded cohort with no lesson plans is not bookable
 * and would misrepresent the feature it exists to demonstrate.
 */
class CourseBatchSeeder extends Seeder
{
    /** The contract's day codes against Carbon's dayOfWeek, where 0 is Sunday. */
    private const DAY_NUMBERS = [
        'SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6,
    ];

    /** [schedule days, total sessions, max capacity, status, start offset in days] */
    private const BATCHES = [
        [['SUN', 'TUE', 'THU'], 12, 20, BatchStatus::ACTIVE, 7],
        [['MON', 'WED'], 16, 15, BatchStatus::ACTIVE, 14],
        [['SAT', 'MON', 'WED'], 12, 25, BatchStatus::COMPLETED, -90],
        [['SUN', 'TUE'], 10, 18, BatchStatus::CANCELLED, 3],
    ];

    private const CAPACITIES = [20, 25, 30, 15];

    public function run(): void
    {
        $courses = DB::table('courses')->orderBy('id')->get(['id', 'branch_id']);

        if ($courses->isEmpty()) {
            $this->command->warn('No courses found. Skipping course batch seeding.');

            return;
        }

        $this->sizeCourses($courses->pluck('id'));

        $now = now();
        $seeded = 0;

        foreach ($courses->groupBy('branch_id') as $branchId => $branchCourses) {
            $creatorId = DB::table('employees')->where('branch_id', $branchId)->value('id');

            if (! $creatorId) {
                continue;   // nobody at this branch could have opened a cohort
            }

            $holidays = $this->holidayDates((int) $branchId);

            foreach (self::BATCHES as $index => [$days, $total, $maxCapacity, $status, $offset]) {
                $course = $branchCourses->values()->get($index);

                if (! $course) {
                    break;   // fewer courses at this branch than batch templates
                }

                $instructor = $this->instructorFor($course->id);

                if (! $instructor) {
                    continue;   // a cohort with no instructor is not a cohort
                }

                $dates = $this->sessionDates(
                    $now->copy()->addDays($offset)->startOfDay(), $days, $total, $holidays
                );

                // Inserted with a placeholder and stamped from the id afterwards, exactly
                // as the service does — the code is derived from the row, not guessed
                // ahead of it.
                $batchId = DB::table('course_batches')->insertGetId([
                    'code' => 'BATCH-SEED-'.$branchId.'-'.$index,
                    'course_id' => $course->id,
                    'branch_id' => $branchId,
                    'teacher_id' => $instructor['teacher_id'],
                    'instructor_name' => $instructor['name'],
                    'start_date' => $dates[0] ?? $now->copy()->addDays($offset)->toDateString(),
                    'schedule_days' => json_encode($days),
                    'total_sessions' => $total,
                    'max_capacity' => $maxCapacity,
                    'status' => $status->value,
                    'created_by' => $creatorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('course_batches')->where('id', $batchId)->update(['code' => 'BATCH-'.$batchId]);

                $sessions = [];

                foreach ($dates as $position => $date) {
                    // lesson_plans.plan_date is a string column, not a date one.
                    $lessonPlanId = DB::table('lesson_plans')->insertGetId([
                        'teacher_id' => $instructor['teacher_id'],
                        'plan_date' => $date,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $sessions[] = [
                        'course_batch_id' => $batchId,
                        'lesson_plan_id' => $lessonPlanId,
                        'sequence' => $position + 1,
                        'session_date' => $date,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('course_batch_sessions')->insert($sessions);
                $seeded++;
            }
        }

        if ($seeded === 0) {
            $this->command->warn('No branch had both staff and an instructor. Skipping course batch seeding.');
        }
    }

    /**
     * Cycle a capacity onto every course but the last two, which stay null on purpose.
     * Grouped into one UPDATE per value rather than one per course.
     */
    private function sizeCourses(Collection $courseIds): void
    {
        $sizable = $courseIds->count() > 2 ? $courseIds->slice(0, -2) : $courseIds;
        $groups = [];

        foreach ($sizable->values() as $index => $id) {
            $groups[self::CAPACITIES[$index % count(self::CAPACITIES)]][] = $id;
        }

        foreach ($groups as $capacity => $ids) {
            DB::table('courses')->whereIn('id', $ids)->update(['capacity' => $capacity]);
        }
    }

    /**
     * The instructor booked on the course. The name is assembled in PHP, not in SQL:
     * `users` has no name column, and CONCAT is not portable to the SQLite CI runs on.
     *
     * @return array{teacher_id: int, name: string}|null
     */
    private function instructorFor(int $courseId): ?array
    {
        $row = DB::table('teacher_courses')
            ->join('teachers', 'teacher_courses.teacher_id', '=', 'teachers.id')
            ->join('employees', 'teachers.employee_id', '=', 'employees.id')
            ->join('users', 'employees.user_id', '=', 'users.id')
            ->where('teacher_courses.course_id', $courseId)
            ->orderBy('teachers.id')
            ->first(['teachers.id as teacher_id', 'users.first_name', 'users.middle_name', 'users.last_name']);

        if (! $row) {
            return null;
        }

        return [
            'teacher_id' => (int) $row->teacher_id,
            'name' => trim(implode(' ', array_filter([$row->first_name, $row->middle_name, $row->last_name]))),
        ];
    }

    /** Every closed day at this branch, institute-wide holidays included, as a date set. */
    private function holidayDates(int $branchId): array
    {
        $dates = [];

        $rows = DB::table('holidays')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->get(['start_date', 'end_date']);

        foreach ($rows as $row) {
            $cursor = Carbon::parse($row->start_date)->startOfDay();
            $end = Carbon::parse($row->end_date)->startOfDay();

            while ($cursor->lessThanOrEqualTo($end)) {
                $dates[$cursor->toDateString()] = true;
                $cursor->addDay();
            }
        }

        return $dates;
    }

    /**
     * Walk forward emitting one date per scheduled weekday until `total` of them exist,
     * skipping holidays — a cohort that would have ended on a closed day runs one day
     * longer instead of quietly losing a session.
     *
     * @return list<string>
     */
    private function sessionDates(Carbon $start, array $days, int $total, array $holidays): array
    {
        $wanted = array_map(fn (string $day) => self::DAY_NUMBERS[$day], $days);
        $cursor = $start->copy();
        $dates = [];
        // Bounded: seven weeks per session is far past any real schedule, and a bad
        // template must not spin the seeder forever.
        $limit = $total * 49;

        while (count($dates) < $total && $limit-- > 0) {
            $date = $cursor->toDateString();

            if (in_array($cursor->dayOfWeek, $wanted, true) && ! isset($holidays[$date])) {
                $dates[] = $date;
            }

            $cursor->addDay();
        }

        return $dates;
    }
}
