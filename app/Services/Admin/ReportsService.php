<?php

namespace App\Services\Admin;

use App\Enums\BatchStatus;
use App\Enums\InventoryTxType;
use App\Enums\TreasuryLogType;
use App\Interfaces\Admin\ReportsServiceInterface;
use App\Models\Announcement;
use App\Models\Complaint;
use App\Models\CourseBatch;
use App\Models\InventoryOperation;
use App\Models\InventoryStock;
use App\Models\MainTreasuryLog;
use App\Models\StudentCourse;
use App\Models\Teacher;
use Carbon\CarbonPeriod;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Override;

/**
 * The three computed reads of spec §5.3, plus complaint triage and announcement CRUD:
 * they live in one class because the Postman folder groups them (spec §4.1).
 *
 * Two rules shape nearly every query here:
 *
 * 1. **No date SQL.** CI runs SQLite, where DATE_FORMAT does not exist and MONTH()/YEAR()
 *    behave differently from MySQL's. Rows are fetched over the window and grouped in
 *    PHP; the volume is one branch's treasury logs and enrolments over twelve months.
 * 2. **The branch arrives explicitly.** `withoutGlobalScope('branch')` on the models
 *    carrying BelongsToBranch — never `withoutGlobalScopes()`, which would drop the
 *    soft-delete scope with it — so the predicate written here is the only one that applies and the
 *    query cannot silently change meaning with the caller.
 *
 * Neither `students` nor `teachers` has a branch_id column — the plan's phrasing
 * ("counts `students`") is shorthand. A student's branch is their enrolment's
 * (`student_course.branch_id`, the rule ResolvesStudentContext already states); a
 * teacher's is their employee profile's.
 */
class ReportsService implements ReportsServiceInterface
{
    /** Both charts and the financial report cover the same trailing window. */
    private const CHART_MONTHS = 12;

    /** At or below this many units an item reads "Low Stock" (zero reads Out of Stock). */
    public const LOW_STOCK_THRESHOLD = 10;

    #[Override]
    public function overview(int $branchId): array
    {
        $now = Carbon::now();
        $monthStart = $now->copy()->startOfMonth();
        $priorMonthStart = $monthStart->copy()->subMonth();
        $windowStart = $monthStart->copy()->subMonths(self::CHART_MONTHS - 1);

        $enrolments = $this->enrolmentDates($branchId);
        $logs = $this->treasuryRows($branchId, $windowStart);

        $studentsNow = $enrolments->count();
        $studentsBefore = $enrolments->filter(fn (Carbon $at) => $at->lt($monthStart))->count();

        $revenueThisMonth = $this->sumBetween($logs, TreasuryLogType::INCOME, $monthStart, null);
        $revenueLastMonth = $this->sumBetween($logs, TreasuryLogType::INCOME, $priorMonthStart, $monthStart);

        return [
            'cards' => [
                'totalStudents' => [
                    'value' => $studentsNow,
                    'percentageChange' => $this->percentageChange($studentsNow, $studentsBefore),
                ],
                'activeCourses' => [
                    'value' => $this->activeCourseCount($branchId, null),
                    // created_at is a proxy for "started this week" — recorded as open
                    // item 5 in spec §8.
                    'newThisWeek' => $this->activeCourseCount($branchId, $now->copy()->subWeek()),
                ],
                'totalTeachers' => [
                    'value' => $this->teacherCount($branchId, null),
                    'newJoined' => $this->teacherCount($branchId, $monthStart),
                ],
                'totalRevenue' => [
                    'value' => $revenueThisMonth,
                    // SYP, not the contract's USD (spec §1 decision 9).
                    'currency' => 'SYP',
                    'percentageChange' => $this->percentageChange($revenueThisMonth, $revenueLastMonth),
                ],
            ],
            'charts' => [
                'studentGrowth' => $this->months($windowStart)
                    ->map(fn (Carbon $month) => [
                        'month' => $month->format('M Y'),
                        'students' => $enrolments
                            ->filter(fn (Carbon $at) => $at->format('Y-m') === $month->format('Y-m'))
                            ->count(),
                    ])->all(),
                'revenue' => $this->months($windowStart)
                    ->map(fn (Carbon $month) => [
                        'month' => $month->format('M Y'),
                        'revenue' => $this->sumOfMonth($logs, TreasuryLogType::INCOME, $month),
                        'currency' => 'SYP',
                    ])->all(),
            ],
        ];
    }

    #[Override]
    public function financial(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        $windowStart = Carbon::now()->startOfMonth()->subMonths(self::CHART_MONTHS - 1);
        $logs = $this->treasuryRows($branchId, $windowStart);

        // Newest month first: the screen opens on the month the admin is living in.
        $rows = $this->months($windowStart)
            ->map(function (Carbon $month) use ($logs) {
                $revenue = $this->sumOfMonth($logs, TreasuryLogType::INCOME, $month);
                $expenses = $this->sumOfMonth($logs, TreasuryLogType::EXPENSE, $month);

                return [
                    'period' => $month,
                    'revenue' => $revenue,
                    'expenses' => $expenses,
                    'profit' => round($revenue - $expenses, 2),
                ];
            })
            ->reverse()
            ->values();

        return $this->paginate($rows, $perPage);
    }

    #[Override]
    public function inventory(int $branchId, string $filter, int $perPage = 10): LengthAwarePaginator
    {
        $since = $this->windowStart($filter);

        $movement = InventoryOperation::where('branch_id', $branchId)
            ->where('created_at', '>=', $since)
            ->get(['inventory_item_id', 'tx_type', 'quantity'])
            ->groupBy('inventory_item_id')
            // Direction is derived from the type, exactly as InventoryService derives it
            // when the stock actually moves: a return adds, a sale or an issue removes.
            ->map(fn (Collection $ops) => (int) $ops->sum(
                fn (InventoryOperation $op) => $op->tx_type === InventoryTxType::RETURN
                    ? $op->quantity
                    : -$op->quantity
            ));

        // Ordered by item, the Phase 2 ground rule: no caller sorts for itself.
        $rows = InventoryStock::with('item')
            ->where('branch_id', $branchId)
            ->orderBy('inventory_item_id')
            ->get()
            ->map(fn (InventoryStock $stock) => [
                'item' => $stock->item,
                'quantity' => (int) $stock->quantity,
                'change' => (int) ($movement[$stock->inventory_item_id] ?? 0),
            ])
            ->values();

        return $this->paginate($rows, $perPage);
    }

    #[Override]
    public function complaints(int $branchId, int $perPage = 10): LengthAwarePaginator
    {
        // `complaints` carries branch_id itself, so no join through employees or
        // student_course is needed here. The scope is dropped and the predicate written
        // by hand so the query cannot change meaning with the caller.
        return Complaint::withoutGlobalScope('branch')
            ->with(['complainant', 'accused', 'resolver.user'])
            ->where('branch_id', $branchId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    #[Override]
    public function resolveComplaint(int $branchId, int $id, string $status, int $employeeId): Complaint
    {
        $complaint = $this->ownComplaint($branchId, $id);

        // The column is an enum of lowercase values; the contract speaks Title Case.
        $status = strtolower($status);

        $complaint->update([
            'status' => $status,
            // resolved_by constrains `employees`, not `users` — this is the acting
            // employee's id, never the user's.
            'resolved_by' => $employeeId,
            // Stamped only when the ticket actually closes. Re-opening a resolved
            // complaint clears the stamp rather than leaving a closing time on an
            // open ticket.
            'resolved_at' => $status === 'resolved' ? Carbon::now() : null,
        ]);

        return $complaint->fresh(['complainant', 'accused', 'resolver.user']);
    }

    #[Override]
    public function announcements(int $branchId): Collection
    {
        // withoutGlobalScope('branch') — never withoutGlobalScopes(), which would drop
        // SoftDeletingScope and resurrect deleted posts. The trait's `branch_id = X`
        // excludes NULL, and NULL is exactly what an institute-wide post carries, so the
        // predicate is rewritten here to take the branch's rows AND the global ones.
        return Announcement::withoutGlobalScope('branch')
            ->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    #[Override]
    public function storeAnnouncement(int $branchId, int $adminUserId, array $data): Announcement
    {
        // branch_id explicitly: BelongsToBranch is read-side only and never populates it
        // on insert. A post added here belongs to the poster's branch; the global rows
        // are seeded or written elsewhere.
        $announcement = Announcement::create([
            'branch_id' => $branchId,
            'admin_id' => $adminUserId,
            'title' => $data['title'],
            'description' => $data['content'] ?? null,
        ]);

        return $this->stampDate($announcement, $data['date'] ?? null);
    }

    #[Override]
    public function updateAnnouncement(int $branchId, int $id, array $data): Announcement
    {
        $announcement = $this->ownAnnouncement($branchId, $id);

        $announcement->update([
            'title' => $data['title'],
            'description' => $data['content'] ?? null,
        ]);

        return $this->stampDate($announcement, $data['date'] ?? null);
    }

    #[Override]
    public function deleteAnnouncement(int $branchId, int $id): void
    {
        // Soft delete: the table carries softDeletes for exactly this, and the delete is
        // half of what makes a post read "Inactive" (see AnnouncementResource).
        $this->ownAnnouncement($branchId, $id)->delete();
    }

    /**
     * The contract sends a `date` with every announcement and there is no date column:
     * the posting date IS `created_at`. It is written with forceFill()->saveQuietly()
     * because timestamps are not fillable — a create() carrying 'created_at' silently
     * dates the row today.
     */
    private function stampDate(Announcement $announcement, ?string $date): Announcement
    {
        if ($date !== null) {
            $announcement->forceFill(['created_at' => Carbon::parse($date)])->saveQuietly();
        }

        return $announcement->fresh();
    }

    /**
     * 404 rather than 403 for another branch's row: the caller has no business knowing
     * the id exists. Global (branch_id NULL) announcements are readable by every branch
     * but writable by none of them through this route — an institute-wide post is not
     * one branch's to edit.
     */
    private function ownAnnouncement(int $branchId, int $id): Announcement
    {
        return Announcement::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->findOrFail($id);
    }

    private function ownComplaint(int $branchId, int $id): Complaint
    {
        return Complaint::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->findOrFail($id);
    }

    /** The first day of each of the trailing months, oldest first. */
    private function months(Carbon $windowStart): Collection
    {
        return collect(
            CarbonPeriod::create($windowStart->copy(), '1 month', self::CHART_MONTHS)->toArray()
        )->map(fn ($date) => Carbon::instance($date));
    }

    /**
     * Every enrolment date this branch has, as Carbon instances. One student enrolling
     * twice counts once: the card says "students", not "enrolments".
     */
    private function enrolmentDates(int $branchId): Collection
    {
        return StudentCourse::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->orderBy('id')
            ->get(['student_id', 'created_at'])
            ->unique('student_id')
            ->map(fn (StudentCourse $row) => Carbon::instance($row->created_at))
            ->values();
    }

    /** The window's treasury rows, reduced to the three fields the reports read. */
    private function treasuryRows(int $branchId, Carbon $windowStart): Collection
    {
        return MainTreasuryLog::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->where('created_at', '>=', $windowStart)
            ->get(['transaction_type', 'amount', 'created_at'])
            ->map(fn (MainTreasuryLog $log) => [
                'type' => $log->transaction_type,
                'amount' => (float) $log->amount,
                'at' => Carbon::instance($log->created_at),
            ]);
    }

    private function sumOfMonth(Collection $logs, TreasuryLogType $type, Carbon $month): float
    {
        return $this->sumBetween($logs, $type, $month->copy()->startOfMonth(), $month->copy()->addMonth()->startOfMonth());
    }

    /** `$until` null means "to now". Grouping happens here, in PHP, never in SQL. */
    private function sumBetween(Collection $logs, TreasuryLogType $type, Carbon $from, ?Carbon $until): float
    {
        return round((float) $logs
            ->filter(fn (array $row) => $row['type'] === $type
                && $row['at']->gte($from)
                && ($until === null || $row['at']->lt($until)))
            ->sum('amount'), 2);
    }

    /**
     * A prior period of zero reports 0, not infinity: there is no percentage growth from
     * nothing, and the alternative is a division error on any freshly opened branch.
     */
    private function percentageChange(float $current, float $prior): int
    {
        return $prior > 0 ? (int) round((($current - $prior) / $prior) * 100) : 0;
    }

    private function activeCourseCount(int $branchId, ?Carbon $since): int
    {
        $batches = CourseBatch::where('branch_id', $branchId)
            ->where('status', BatchStatus::ACTIVE->value);

        if ($since !== null) {
            $batches->where('created_at', '>=', $since);
        }

        return $batches->distinct()->count('course_id');
    }

    private function teacherCount(int $branchId, ?Carbon $since): int
    {
        // withoutGlobalScope('branch'), not withoutGlobalScopes(): the latter would also
        // drop Employee's soft-delete scope and count removed staff as teachers.
        $teachers = Teacher::whereHas(
            'employee',
            fn ($query) => $query->withoutGlobalScope('branch')->where('employees.branch_id', $branchId)
        );

        if ($since !== null) {
            $teachers->where('teachers.created_at', '>=', $since);
        }

        return $teachers->count();
    }

    private function windowStart(string $filter): Carbon
    {
        $now = Carbon::now();

        return match ($filter) {
            'Daily' => $now->copy()->startOfDay(),
            'Weekly' => $now->copy()->startOfWeek(),
            'Yearly' => $now->copy()->startOfYear(),
            default => $now->copy()->startOfMonth(),
        };
    }

    /**
     * These two reports are computed in PHP, so there is no query to paginate. The page
     * comes from the request the same way every cached decorator in the project reads it.
     */
    private function paginate(Collection $rows, int $perPage): LengthAwarePaginator
    {
        $page = max(1, (int) Paginator::resolveCurrentPage());

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        );
    }
}
