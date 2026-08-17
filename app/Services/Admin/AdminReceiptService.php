<?php

namespace App\Services\Admin;

use App\Enums\RegistrationReceiptStatus;
use App\Interfaces\Admin\AdminReceiptServiceInterface;
use App\Models\RegistrationReceipt;
use App\Models\StudentCourse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registration receipts, Admin side (spec §5.5).
 *
 * The Accountant's RegistrationReceiptService COLLECTS on these rows; this service is the
 * missing SEND side. Nothing here touches the treasury — a receipt is a request for money,
 * not money received, and the only cash path in the codebase stays
 * StudentFinanceService::recordPayment().
 */
class AdminReceiptService implements AdminReceiptServiceInterface
{
    /**
     * {@inheritDoc}
     */
    public function index(int $branchId): Collection
    {
        return RegistrationReceipt::query()
            ->with(['studentCourse.student.user', 'studentCourse.course'])
            ->where('branch_id', $branchId)
            // By id, not created_at: two receipts raised in the same second would
            // otherwise come back in engine order.
            ->latest('id')
            ->get();
    }

    /**
     * {@inheritDoc}
     */
    public function send(int $branchId, array $data): RegistrationReceipt
    {
        // Resolved BEFORE the transaction opens: a refusal here has written nothing, so
        // there is nothing to roll back.
        $enrolment = $this->matchEnrolment($branchId, $data['studentName'], $data['course']);

        $received = round((float) $data['receivedAmount'], 2);
        $total = round((float) $data['totalAmountDue'], 2);

        return DB::transaction(function () use ($branchId, $data, $enrolment, $received, $total) {
            $receipt = RegistrationReceipt::create([
                // Placeholder: `code` is UNIQUE and NOT NULL and the real value derives
                // from the id, which does not exist until after the insert. Both writes
                // are inside one transaction, so no reader ever sees the placeholder.
                'code' => 'REC-PENDING-'.uniqid(),
                'branch_id' => $branchId,
                'student_course_id' => $enrolment->id,
                'total_amount_usd' => $total,
                // The contract's `receivedAmount` is money still TO BE collected, not
                // money already taken — owner ruling, 2026-08-17. It goes to
                // `required_now_usd`, which the accountant's collect() strict-matches
                // against, and `paid_amount_usd` starts at 0.
                //
                // The alternative (booking it as already paid) was rejected because
                // nothing here writes a treasury voucher: the receipt would record cash
                // the branch has no log for, and the books and the drawer would disagree
                // by that amount. Every figure that enters the books does so through
                // collect(), which writes the voucher with it.
                'required_now_usd' => $received,
                'paid_amount_usd' => 0,
                'next_due_date' => $data['dueDate'],
                'status' => RegistrationReceiptStatus::PENDING,
                'notes' => $data['notes'] ?? null,
            ]);

            // Derived from the id rather than a counter — that is what makes it unique
            // without a second table or a race between two concurrent sends.
            $receipt->code = 'REC-'.$receipt->id;
            $receipt->save();

            return $receipt->load(['studentCourse.student.user', 'studentCourse.course']);
        });
    }

    /**
     * Resolve the contract's name pair to exactly one live enrolment.
     *
     * The contract addresses the student and the course BY NAME, not by id (spec §5.5).
     * Names are not unique, so this refuses anything it cannot resolve to exactly one row.
     * Taking the first match would book a payment against the wrong student, which is the
     * worst thing this endpoint could do and is silent when it happens.
     *
     * Scoped to the caller's branch and to live enrolments: a withdrawn enrolment is not
     * something a new registration receipt can be raised against.
     */
    private function matchEnrolment(int $branchId, string $studentName, string $courseName): StudentCourse
    {
        $matches = StudentCourse::query()
            ->where('student_course.branch_id', $branchId)
            ->whereNull('student_course.withdrawn_at')
            ->whereHas('course', fn ($q) => $q->where('course_name', $courseName))
            ->with(['student.user', 'course'])
            ->get()
            ->filter(function (StudentCourse $enrolment) use ($studentName) {
                $user = $enrolment->student?->user;

                if ($user === null) {
                    return false;
                }

                // Compared in PHP, deliberately. CONCAT_WS is MySQL-only and SQLite's ||
                // would need a second codepath — exactly the divergence the both-engines
                // constraint exists to prevent. `users` has no `name` column either, so
                // the full name is built here from its three parts; array_filter drops a
                // null middle name so the result never carries a double space.
                $full = implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name]));

                return mb_strtolower(trim($full)) === mb_strtolower(trim($studentName));
            })
            ->values();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        throw ValidationException::withMessages([
            'studentName' => $matches->isEmpty()
                ? "No live enrolment found for \"{$studentName}\" on \"{$courseName}\" at this branch."
                : "\"{$studentName}\" matches {$matches->count()} enrolments on \"{$courseName}\". "
                    .'Raise the receipt from the student record instead so the right one is used.',
        ]);
    }
}
