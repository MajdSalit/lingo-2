<?php

namespace App\Services\Admin;

use App\Enums\TreasuryLogType;
use App\Interfaces\Admin\HomePageServiceInterface;
use App\Models\AdminTreasuryLog;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Role;
use App\Models\StudentCourse;
use App\Models\Teacher;
use Carbon\Carbon;
use Override;

class HomePageService implements HomePageServiceInterface
{
    #[Override]
    public function getAdminGetHomePageStats(): array
    {
        $thisMonth = Carbon::now()->startOfMonth();
        $lastMonth = Carbon::now()->subMonth()->startOfMonth();

        // Students have no branch of their own — a student matters to this admin when
        // they enrol in one of their branch's courses. student_course carries branch_id
        // and uses BelongsToBranch, so the admin's branch is applied automatically,
        // exactly like Course::count() below.
        $totalStudents = StudentCourse::distinct('student_id')->count('student_id');

        $totalCourses = Course::count();

        $teacherRoleId = Role::where('name', 'Teacher')->value('id');

        // Teachers are Employees linked to the 'Teacher' role
        $totalTeachers = Employee::whereHas('user.roles', function ($query) use ($teacherRoleId) {
            $query->where('roles.id', $teacherRoleId);
        })->count();

        // --- month-over-month movement, replacing the hardcoded '+8%' / '+3' / '+2' ---
        $studentsThisMonth = $this->distinctStudentsSince($thisMonth);
        $studentsLastMonth = $this->distinctStudentsBetween($lastMonth, $thisMonth);

        $coursesThisMonth = Course::where('created_at', '>=', $thisMonth)->count();
        $coursesLastMonth = Course::whereBetween('created_at', [$lastMonth, $thisMonth])->count();

        $teachersThisMonth = Teacher::where('created_at', '>=', $thisMonth)->count();
        $teachersLastMonth = Teacher::whereBetween('created_at', [$lastMonth, $thisMonth])->count();

        $revenueThisMonth = $this->revenueSince($thisMonth);
        $revenueLastMonth = $this->revenueBetween($lastMonth, $thisMonth);

        return [
            'statistics' => [
                'total_students' => $totalStudents,
                'student_increase_percentage' => $this->percentageChange($studentsLastMonth, $studentsThisMonth),
                'active_courses_count' => $totalCourses,
                'active_courses_increase' => $this->absoluteChange($coursesLastMonth, $coursesThisMonth),
                'total_teachers' => $totalTeachers,
                'teachers_increase' => $this->absoluteChange($teachersLastMonth, $teachersThisMonth),
                'total_revenue' => $this->totalRevenue(),
                'revenue_increase_percentage' => $this->percentageChange($revenueLastMonth, $revenueThisMonth),
            ],
            'student_registrations' => $this->getMonthlyStudentRegistrations(),
        ];
    }

    /** Every income movement in this branch's admin treasury, all time. */
    private function totalRevenue(): float
    {
        return (float) AdminTreasuryLog::where('transaction_type', TreasuryLogType::INCOME->value)
            ->sum('amount');
    }

    private function revenueSince(Carbon $from): float
    {
        return (float) AdminTreasuryLog::where('transaction_type', TreasuryLogType::INCOME->value)
            ->where('created_at', '>=', $from)
            ->sum('amount');
    }

    private function revenueBetween(Carbon $from, Carbon $to): float
    {
        return (float) AdminTreasuryLog::where('transaction_type', TreasuryLogType::INCOME->value)
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount');
    }

    private function distinctStudentsSince(Carbon $from): int
    {
        return StudentCourse::where('created_at', '>=', $from)
            ->distinct('student_id')->count('student_id');
    }

    private function distinctStudentsBetween(Carbon $from, Carbon $to): int
    {
        return StudentCourse::whereBetween('created_at', [$from, $to])
            ->distinct('student_id')->count('student_id');
    }

    /** '+8%' / '-4%'. A rise from nothing is reported as +100%, never a division by zero. */
    private function percentageChange(float $previous, float $current): string
    {
        if ($previous <= 0.0) {
            return $current > 0.0 ? '+100%' : '+0%';
        }

        $change = (($current - $previous) / $previous) * 100;

        return sprintf('%+d%%', (int) round($change));
    }

    /** '+3' / '-1' — a count difference, not a ratio. */
    private function absoluteChange(int $previous, int $current): string
    {
        return sprintf('%+d', $current - $previous);
    }

    private function getMonthlyStudentRegistrations(): array
    {
        $sixMonthsAgo = Carbon::now()->subMonths(5)->startOfMonth();

        // student_course is branch-scoped by BelongsToBranch, so no join through Course
        // is needed to reach the admin's branch.
        // The month grouping is done in PHP rather than SQL: DATE_FORMAT is MySQL-only and
        // the suite also has to pass on SQLite in CI.
        return StudentCourse::where('created_at', '>=', $sixMonthsAgo)
            ->orderBy('created_at')
            ->pluck('created_at')
            ->groupBy(fn ($date) => Carbon::parse($date)->format('M'))
            ->map(fn ($rows, $month) => ['month' => $month, 'student_count' => $rows->count()])
            ->values()
            ->all();
    }
}
