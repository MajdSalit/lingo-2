<?php

namespace App\Interfaces\Accountant;

use App\Exceptions\Accountant\AccountantApiException;
use App\Models\Course;
use App\Models\CourseBatch;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Courses, their occupancy, and the cohorts (شعب) that run them — endpoints 1-3 of the
 * courses folder.
 *
 * One interface for all three because they are one screen: the accountant reads the
 * course list, opens a cohort against a row on it, and prints that course's contract.
 * Splitting them would mean two services sharing the same `courses_version` counter and
 * bumping it for each other by hand.
 *
 * Branch handling is EXPLICIT (spec §4.1): neither CourseBatch nor CourseBatchSession
 * uses BelongsToBranch, and Course's global scope is inert whenever nobody is
 * authenticated — which is how a console call or a unit test would silently read every
 * branch in the institute. So the branch arrives as an argument and every predicate is
 * written by hand.
 *
 * `contractPdf()` takes no branch on purpose, and that is the §4.1 table's own omission:
 * printing a course's contract is a read like the shipping board, open to any
 * authenticated accountant.
 *
 * Signatures are final: the Cached and Logged decorators are written against this shape,
 * and a method whose signature moves afterwards is a method those layers stop covering.
 */
interface CourseBatchServiceInterface
{
    /**
     * The branch's courses with their occupancy, plus the figures that are only true of
     * the whole set.
     *
     * Deliberately unpaginated — spec §5's key is `courses_v{n}_{branchId}` with no page
     * in it, and the stats it carries (average occupancy, expected revenue) describe the
     * full list rather than whichever slice of it the caller happened to ask for.
     *
     * A course with a null or zero capacity reports `occupancy_rate` as null and is left
     * OUT of the average (spec §2.2): counting a course nobody has sized as 0% would drag
     * the institute's figure down with a number no one ever entered.
     *
     * @return array{stats: array{total_courses: int, sized_courses: int, total_enrolled: int, average_occupancy_rate: float, total_expected_revenue_syp_new: float}, courses: Collection<int, Course>}
     */
    public function courses(int $branchId): array;

    /**
     * Open a cohort and generate its timetable — the endpoint's actual work, not a side
     * effect: the contract's success message is تم توليد جدول الجلسات بنجاح.
     *
     * All of spec §4.2 in one transaction: resolve the course and the instructor, insert
     * the batch, stamp `code = 'BATCH-'.id`, emit `totalSessions` dated sessions on the
     * scheduled weekdays while skipping holidays, give each one its `lesson_plans` row,
     * and write the audit line last. A cohort whose schedule cannot be generated must not
     * exist.
     *
     * @param  array{courseId?: int|string, branchId?: int|null, instructorId?: int|null, instructorName?: string|null, startDate?: string, scheduleDays?: array<int, string>, totalSessions?: int, maxCapacity?: int}  $data
     *
     * @throws AccountantApiException 403, a branch other than the caller's
     * @throws ValidationException 422, unknown course or instructor, or a schedule that cannot be placed
     */
    public function createBatch(array $data, int $branchId, int $employeeId): CourseBatch;

    /**
     * The course's signed contract as a downloadable file.
     *
     * STUBBED, exactly as FinancialReportService::export() is: `barryvdh/laravel-dompdf`
     * is still absent from composer.json (spec §2.7), so this returns the URL contract
     * and renders nothing. `courses.contract` holds the text that will be rendered.
     *
     * @return array{download_url: string, file_name: string, expires_at: string}
     *
     * @throws ModelNotFoundException 404, unknown course
     */
    public function contractPdf(int $courseId): array;
}
