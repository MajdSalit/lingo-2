<?php

namespace App\Interfaces\Accountant;

use App\Exceptions\Accountant\AccountantApiException;
use App\Models\DashboardActivityDismissal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The accountant's landing page (spec §4, endpoints 25-27).
 *
 * **⚠️ Both read shapes here are INFERRED, not contracted.** The v4 descriptions for
 * `/dashboard/overview` and `/dashboard/activities` carry a ⚠️ of their own saying that
 * `AccDashboardContainer.jsx` was never supplied and the shapes were read off the View's
 * props (spec §2.9). Everything below is built to the mock as given — including the
 * pre-formatted `"$128,500"` and `"+12.4%"` strings, which are strings in the mock and so
 * are strings here — with the numeric values supplied alongside under `*_syp_new` keys so
 * a frontend can stop parsing display text whenever it likes. Expect reshaping when the
 * real container lands; this is the pair of endpoints most likely to move.
 *
 * The dismissal is the part that is NOT negotiable. `DELETE /dashboard/activities/{id}`
 * does not delete anything from `audit_logs`: the trail is append-only by design (Phase 3
 * §2.3) and a dashboard that could erase it would be the worst change in this project. The
 * verb is honoured at the URL and what it removes is the line's place on *this*
 * accountant's feed — per-employee, non-destructive, and invisible to everybody else.
 */
interface DashboardServiceInterface
{
    /**
     * The branch's headline figures for a window (endpoint 25).
     *
     * `$timeframe` is one of `week`, `month`, `quarter`, `year`; anything else is treated
     * as `month`, which is what the mock's `monthlyRevenue` card is named for. The window
     * runs from the start of the current period to NOW, and `growth` compares it against
     * the SAME ELAPSED SLICE of the previous period — a full previous month against three
     * days of this one would report a collapse every time the month turned over.
     *
     * Every number is read from the database; nothing here is stubbed. The only invented
     * values are the display strings' formatting.
     */
    public function overview(int $branchId, string $timeframe = 'month'): array;

    /**
     * The recent-operations feed (endpoint 26): `audit_logs`, newest first, **minus the
     * lines this employee has dismissed**.
     *
     * Nothing new is recorded for it (spec §2.8) — the trail is already written by
     * sixteen call sites through AuditLogger, and this is a second reader of it beside
     * `GET /system/audit-logs`.
     *
     * Scoped to `$branchId` plus the branchless rows a console or scheduled operation
     * leaves behind, exactly as the audit trail is (spec §4.1). `$employeeId` is a
     * parameter rather than something derived here because the dismissal set is
     * per-person: two colleagues at one branch are asking different questions and must
     * not share an answer — or a cache entry.
     *
     * `$filters` takes `action`, bounded by the AuditAction enum in the FormRequest.
     */
    public function activities(array $filters, int $branchId, int $employeeId, int $perPage = 15): LengthAwarePaginator;

    /**
     * Hide one audit line from one employee's feed (endpoint 27).
     *
     * Writes a `dashboard_activity_dismissals` row and **nothing else**. The audit line is
     * not deleted, not updated and not soft-deleted; `GET /system/audit-logs` keeps
     * serving it to everybody including the dismisser, and every other employee's
     * dashboard keeps showing it.
     *
     * Idempotent: dismissing twice returns the first dismissal rather than colliding with
     * the table's `unique(employee_id, audit_log_id)`. Somebody double-clicking a card
     * must not see a 500.
     *
     * @throws ModelNotFoundException 404 no such audit line
     * @throws AccountantApiException 403 the line belongs to another branch
     */
    public function dismissActivity(int $auditLogId, int $employeeId, int $branchId): DashboardActivityDismissal;
}
